<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\GeneralSetting;
use App\Models\StorageMigration;
use App\Services\Marvx\MarvxClient;
use App\Services\Marvx\StorageKeyCollector;
use Illuminate\Support\Facades\Http;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Admin screen for moving the media library from AWS S3 to MarvX and switching
 * the storefront over to read from it.
 *
 * The move runs in batches driven by the browser rather than a queue: the
 * container has no worker (supervisor runs php-fpm, nginx and cron only) and
 * QUEUE_CONNECTION=sync, so a dispatched job would execute inline and die on
 * the 300s request cap. Batching also makes the run resumable and lets the
 * admin watch progress.
 */
class StorageController extends Controller
{
    /** Files moved per AJAX call. Small enough to finish well inside 300s. */
    protected const BATCH_SIZE = 15;

    public function index()
    {
        $pageTitle = 'Storage & Migration';
        $client    = new MarvxClient();
        $migration = StorageMigration::latest()->first();

        return view('admin.storage.index', compact('pageTitle', 'client', 'migration'));
    }

    /** Verify the MarvX credentials, bucket and file endpoint end to end. */
    public function test()
    {
        $client = new MarvxClient();

        if (!$client->isConfigured()) {
            return response()->json([
                'ok'      => false,
                'message' => 'MARVX_TOKEN and MARVX_BUCKET_ID are not set yet.',
            ]);
        }

        $probe = $client->probe();

        $ok = $probe['token_ok']
            && $probe['bucket_found']
            && ($probe['upload']['ok'] ?? false);

        return response()->json(['ok' => $ok, 'probe' => $probe]);
    }

    /** Make the configured bucket public so the storefront can read its files. */
    public function makePublic()
    {
        $client = new MarvxClient();
        $result = $client->setBucketPublic($client->bucketId(), true);

        if (!$result['ok']) {
            $scope = $result['error']['required_scope'] ?? null;
            $notify[] = ['error', 'Could not make the bucket public — ' . $result['error']['message']
                . ($scope ? ' (needs scope: ' . $scope . ')' : '')];
            return back()->withNotify($notify);
        }

        $notify[] = ['success', 'Bucket is public. Its address is ' . ($result['data']['public_url'] ?? 'unknown')];
        return back()->withNotify($notify);
    }

    /**
     * Build the file list and open a run. Listing happens once, here, so each
     * later batch is a straight consume with no repeated bucket listing.
     */
    public function start(Request $request)
    {
        $client = new MarvxClient();

        // Files can also be sitting on the local public/ disk — from before S3
        // was switched on, or from a deploy that ran with the local driver — and
        // an S3-only move would silently leave them behind.
        // s3        — list and read through the S3 API (needs AWS credentials)
        // s3_public  — take the key list from the database and download each
        //              file over the bucket's public URL, so no AWS credentials
        //              are involved. S3 denies public LISTING even on a public
        //              bucket, which is why the database is the index here.
        // public     — the local public/ disk
        $source = in_array($request->source, ['s3', 's3_public', 'public'], true) ? $request->source : 's3';

        if (!$client->isConfigured()) {
            return response()->json(['ok' => false, 'message' => 'MarvX is not configured yet.'], 422);
        }

        if ($running = StorageMigration::whereIn('status', ['pending', 'running'])->first()) {
            return response()->json(['ok' => true, 'migration_id' => $running->id, 'resumed' => true]);
        }

        try {
            $sourceKeys = $source === 's3_public'
                ? (new StorageKeyCollector())->collect()
                : Storage::disk($source)->allFiles();
        } catch (\Throwable $e) {
            return response()->json([
                'ok'      => false,
                'message' => 'Could not list the ' . $source . ' source: ' . $e->getMessage(),
            ], 422);
        }

        if (empty($sourceKeys)) {
            return response()->json([
                'ok'      => false,
                'message' => $source === 's3_public'
                    ? 'No file keys found in the database, so there is nothing to copy.'
                    : 'The source has no files.',
            ], 422);
        }

        // List the destination once rather than asking "does this exist?" for
        // every file. That is one API call per 1000 objects instead of one per
        // object, which matters against the 600 requests a minute limit and
        // makes a re-run after a partial migration cheap.
        $alreadyThere = array_flip($client->allKeys());
        $queue        = [];
        $skipped      = 0;

        foreach ($sourceKeys as $key) {
            if (isset($alreadyThere[$key])) {
                $skipped++;
            } else {
                $queue[] = $key;
            }
        }

        $migration = StorageMigration::create([
            'status'        => 'running',
            'source'        => $source,
            'destination'   => 'marvx',
            'total_files'   => count($sourceKeys),
            'skipped_files' => $skipped,
            'queued_keys'   => array_values($queue),
            'failures'      => [],
            'started_at'    => now(),
        ]);

        if (empty($queue)) {
            $migration->status      = 'completed';
            $migration->finished_at = now();
            $migration->save();
        }

        return response()->json([
            'ok'           => true,
            'migration_id' => $migration->id,
            'total'        => $migration->total_files,
            'already'      => $skipped,
        ]);
    }

    /** Move one batch. The browser calls this repeatedly until done. */
    public function batch(Request $request)
    {
        $migration = StorageMigration::findOrFail($request->migration_id);

        if (!$migration->isRunning()) {
            return response()->json($this->progress($migration));
        }

        $client   = new MarvxClient();
        $queued   = $migration->queued_keys ?: [];
        $failures = $migration->failures ?: [];
        $batch    = array_splice($queued, 0, self::BATCH_SIZE);

        foreach ($batch as $key) {
            try {
                // Nothing is checked for existence here: start() already diffed
                // the two buckets, so everything in the queue is known missing.
                $contents = $this->readSource($migration->source, $key);
                $mime     = $this->guessMime($key);
                $result   = $client->putFile($key, $contents, $mime);

                if ($result['ok']) {
                    $migration->moved_files++;
                    $migration->moved_bytes += strlen($contents);
                } else {
                    $migration->failed_files++;
                    $failures[] = [
                        'key'   => $key,
                        'error' => 'HTTP ' . $result['status'] . ' ' . $result['body'],
                    ];
                }
            } catch (\Throwable $e) {
                $migration->failed_files++;
                $failures[] = ['key' => $key, 'error' => $e->getMessage()];
            }
        }

        $migration->queued_keys = array_values($queued);
        // keep the log bounded; the counters stay exact
        $migration->failures = array_slice($failures, 0, 200);

        if (empty($queued)) {
            $migration->status      = 'completed';
            $migration->finished_at = now();
        }

        $migration->save();

        return response()->json($this->progress($migration));
    }

    public function cancel(Request $request)
    {
        $migration = StorageMigration::findOrFail($request->migration_id);
        $migration->status      = 'cancelled';
        $migration->finished_at = now();
        $migration->save();

        return response()->json($this->progress($migration));
    }

    /**
     * Point the storefront at MarvX, or back at S3.
     *
     * Guarded rather than a bare toggle: switching to a store that has not got
     * the files would break every image on the site, and the admin would only
     * find out by looking at the storefront.
     */
    public function switchDriver(Request $request)
    {
        $target = $request->driver;

        if (!in_array($target, ['s3', 'marvx'], true)) {
            $notify[] = ['error', 'Unknown storage driver.'];
            return back()->withNotify($notify);
        }

        if ($target === 'marvx') {
            $client = new MarvxClient();

            if (!$client->isConfigured()) {
                $notify[] = ['error', 'MarvX is not configured yet, so the storefront cannot read from it.'];
                return back()->withNotify($notify);
            }

            $probe = $client->probe();

            if (!($probe['upload']['ok'] ?? false)) {
                $notify[] = ['error', 'The MarvX connection test must pass before switching. ' . implode(' ', $probe['messages'])];
                return back()->withNotify($notify);
            }

            if (!($probe['bucket_public'] ?? false)) {
                $notify[] = ['error', 'The bucket is still private — its images would not load. Use "Make bucket public" first.'];
                return back()->withNotify($notify);
            }

            // Refuse while a move is unfinished or finished with failures: those
            // files only exist on S3, and switching would 404 them.
            $run = StorageMigration::latest()->first();

            if (!$run || $run->isRunning()) {
                $notify[] = ['error', 'Finish moving the files to MarvX before switching the storefront over.'];
                return back()->withNotify($notify);
            }

            if ($run->failed_files > 0 && !$request->force) {
                $notify[] = ['error', $run->failed_files . ' file(s) failed to move and exist only on S3. '
                    . 'Run the move again, or tick "switch anyway" if you accept those being missing.'];
                return back()->withNotify($notify);
            }
        }

        $general = GeneralSetting::first();
        $general->storage_driver = $target;
        $general->save();

        $notify[] = ['success', $target === 'marvx'
            ? 'The storefront is now serving files from MarvX.'
            : 'Switched back to AWS S3.'];

        return back()->withNotify($notify);
    }

    /**
     * Read one object from whichever source the run is using.
     *
     * s3_public goes over plain HTTPS with no credentials, which works because
     * the bucket serves objects publicly even though it refuses to list them.
     */
    protected function readSource(string $source, string $key): string
    {
        if ($source !== 's3_public') {
            return Storage::disk($source)->get($key);
        }

        $base = rtrim((string) config('filesystems.disks.s3.url'), '/');

        if ($base === '') {
            throw new \RuntimeException('AWS_URL is not set, so the public address of the bucket is unknown.');
        }

        $response = Http::timeout(60)->get($base . '/' . ltrim($key, '/'));

        if ($response->status() === 403) {
            throw new \RuntimeException('403 from S3 — either this file does not exist or the bucket is not publicly readable.');
        }

        if ($response->status() === 404) {
            throw new \RuntimeException('404 — the database references this file but it is not in the bucket.');
        }

        if (!$response->successful()) {
            throw new \RuntimeException('HTTP ' . $response->status() . ' fetching the file from S3.');
        }

        return $response->body();
    }

    protected function progress(StorageMigration $m): array
    {
        return [
            'ok'       => true,
            'status'   => $m->status,
            'total'    => $m->total_files,
            'moved'    => $m->moved_files,
            'skipped'  => $m->skipped_files,
            'failed'   => $m->failed_files,
            'percent'  => $m->percent,
            'done'     => !$m->isRunning(),
            'failures' => array_slice($m->failures ?: [], 0, 10),
            'mb'       => round($m->moved_bytes / 1048576, 2),
        ];
    }

    protected function guessMime(string $key): string
    {
        $map = [
            'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
            'gif' => 'image/gif',  'webp' => 'image/webp', 'svg' => 'image/svg+xml',
            'mp4' => 'video/mp4',  'webm' => 'video/webm', 'mov' => 'video/quicktime',
            'pdf' => 'application/pdf', 'csv' => 'text/csv', 'txt' => 'text/plain',
        ];

        return $map[strtolower(pathinfo($key, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
    }
}

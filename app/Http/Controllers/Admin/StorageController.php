<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\StorageMigration;
use App\Services\Marvx\MarvxClient;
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
        $bucket = $client->setBucketPublic($client->bucketId(), true);

        if (!$bucket) {
            $notify[] = ['error', 'Could not change the bucket to public. Check the token has the storage:buckets scope.'];
            return back()->withNotify($notify);
        }

        $notify[] = ['success', 'Bucket is public. Its address is ' . ($bucket['public_url'] ?? 'unknown')];
        return back()->withNotify($notify);
    }

    /**
     * Build the file list and open a run. Listing happens once, here, so each
     * later batch is a straight consume with no repeated bucket listing.
     */
    public function start()
    {
        $client = new MarvxClient();

        if (!$client->isConfigured()) {
            return response()->json(['ok' => false, 'message' => 'MarvX is not configured yet.'], 422);
        }

        if ($running = StorageMigration::whereIn('status', ['pending', 'running'])->first()) {
            return response()->json(['ok' => true, 'migration_id' => $running->id, 'resumed' => true]);
        }

        try {
            $keys = Storage::disk('s3')->allFiles();
        } catch (\Throwable $e) {
            return response()->json([
                'ok'      => false,
                'message' => 'Could not list the S3 bucket: ' . $e->getMessage(),
            ], 422);
        }

        $migration = StorageMigration::create([
            'status'      => 'running',
            'source'      => 's3',
            'destination' => 'marvx',
            'total_files' => count($keys),
            'queued_keys' => array_values($keys),
            'failures'    => [],
            'started_at'  => now(),
        ]);

        return response()->json([
            'ok'           => true,
            'migration_id' => $migration->id,
            'total'        => $migration->total_files,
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
                // Already there from an earlier run — count it, don't re-upload.
                if ($client->fileExists($key)) {
                    $migration->skipped_files++;
                    continue;
                }

                $contents = Storage::disk('s3')->get($key);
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
            $migration->status      = $migration->failed_files > 0 ? 'completed' : 'completed';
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

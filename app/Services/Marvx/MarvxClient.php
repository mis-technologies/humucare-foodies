<?php

namespace App\Services\Marvx;

use Illuminate\Support\Facades\Http;

/**
 * Client for the MarvX storage API (https://api.marvx.io/v1).
 *
 * MarvX is not S3-compatible: it has its own REST API, bearer-token auth, and
 * presigned two-step uploads, so Laravel's s3 driver cannot be repointed at it.
 *
 * Shapes this client relies on, from the MarvX docs:
 *   - success bodies are wrapped as {"data": ...}
 *   - failures are {"error": {"code", "message", ...}}
 *   - uploads are two steps: ask for an upload_url, then PUT the raw bytes to
 *     it with exactly the headers returned and NO Authorization header
 *   - the rate limit is 600 requests a minute per token; 429 carries Retry-After
 */
class MarvxClient
{
    /** Per the docs. Anything larger is rejected before a request is made. */
    public const MAX_FILE_BYTES = 5 * 1024 * 1024 * 1024;

    /** view-urls accepts at most this many keys per call. */
    public const VIEW_URL_BATCH = 60;

    protected array $config;
    protected ?array $bucketCache = null;

    public function __construct(array $config = null)
    {
        $this->config = $config ?: (array) config('filesystems.disks.marvx', []);
    }

    public function isConfigured(): bool
    {
        return filled($this->config['token'] ?? null)
            && filled($this->config['bucket'] ?? null);
    }

    public function bucketId(): ?string
    {
        return $this->config['bucket'] ?? null;
    }

    /* ---------------------------------------------------------------
       Transport
       --------------------------------------------------------------- */

    /**
     * One API call. Always returns the same shape so callers never have to
     * guess: ['ok', 'status', 'data', 'error' => ['code','message']|null].
     *
     * A 429 is retried once after Retry-After, because the migration screen
     * drives batches back to back and would otherwise trip the 600/min limit.
     */
    protected function api(string $method, string $path, array $json = null, array $query = null, bool $retryOnRateLimit = true): array
    {
        $base = rtrim($this->config['base_uri'] ?? 'https://api.marvx.io/v1', '/');
        $url  = $base . '/' . ltrim($path, '/');

        try {
            $request = Http::withToken($this->config['token'] ?? '')
                ->acceptJson()
                ->timeout(60);

            $response = match (strtoupper($method)) {
                'GET'    => $request->get($url, $query ?: []),
                'DELETE' => $request->delete($url, $query ?: []),
                'PATCH'  => $request->patch($url, $json ?: []),
                default  => $request->post($url, $json ?: []),
            };
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => 0, 'data' => null,
                    'error' => ['code' => 'transport', 'message' => $e->getMessage()]];
        }

        if ($response->status() === 429 && $retryOnRateLimit) {
            $wait = (int) ($response->header('Retry-After') ?: 2);
            sleep(min(max($wait, 1), 30));
            return $this->api($method, $path, $json, $query, false);
        }

        $body = $response->json() ?: [];

        if (!$response->successful()) {
            $err = $body['error'] ?? [];
            return [
                'ok'     => false,
                'status' => $response->status(),
                'data'   => null,
                'error'  => [
                    'code'    => $err['code'] ?? 'http_' . $response->status(),
                    'message' => $err['message'] ?? $this->defaultMessage($response->status()),
                    'required_scope' => $err['required_scope'] ?? null,
                ],
            ];
        }

        // success bodies are wrapped in {"data": ...}
        return ['ok' => true, 'status' => $response->status(),
                'data' => array_key_exists('data', $body) ? $body['data'] : $body, 'error' => null];
    }

    protected function defaultMessage(int $status): string
    {
        return match ($status) {
            401 => 'The MarvX token is missing, wrong or expired.',
            402 => 'MarvX storage quota exceeded.',
            403 => 'The token does not have the required scope.',
            404 => 'Bucket or file not found.',
            409 => 'That bucket name is already taken.',
            422 => 'MarvX rejected the request as invalid.',
            429 => 'Rate limited by MarvX (600 requests a minute per token).',
            default => 'MarvX returned HTTP ' . $status . '.',
        };
    }

    /* ---------------------------------------------------------------
       Keys
       --------------------------------------------------------------- */

    /** The docs forbid a leading slash, "." / ".." segments, and >1024 bytes. */
    public function keyError(string $key): ?string
    {
        if ($key === '' || str_starts_with($key, '/')) {
            return 'Key must be a relative path with no leading slash.';
        }
        if (strlen($key) > 1024) {
            return 'Key is longer than 1024 bytes.';
        }
        foreach (explode('/', $key) as $segment) {
            if ($segment === '.' || $segment === '..' || $segment === '') {
                return 'Key may not contain empty, "." or ".." segments.';
            }
        }
        return null;
    }

    /* ---------------------------------------------------------------
       Buckets
       --------------------------------------------------------------- */

    public function listBuckets(): array
    {
        $r = $this->api('GET', '/storage/buckets');
        return $r['ok'] ? (array) $r['data'] : [];
    }

    /** The configured bucket's record, fetched once per request. */
    public function bucket(): ?array
    {
        if ($this->bucketCache !== null) {
            return $this->bucketCache ?: null;
        }

        foreach ($this->listBuckets() as $b) {
            if ((string) ($b['id'] ?? '') === (string) $this->bucketId()) {
                return $this->bucketCache = $b;
            }
        }

        $this->bucketCache = [];
        return null;
    }

    public function setBucketPublic(string $bucketId, bool $isPublic = true): array
    {
        $this->bucketCache = null;
        return $this->api('PATCH', '/storage/buckets/' . $bucketId, ['is_public' => $isPublic]);
    }

    /* ---------------------------------------------------------------
       Files
       --------------------------------------------------------------- */

    /**
     * Upload. Two steps per the docs: ask the API for a presigned URL, then PUT
     * the bytes straight to it with exactly the headers it returned and no
     * Authorization header — the signature covers the length and content type,
     * so both must match what was requested.
     */
    public function putFile(string $key, string $contents, string $mime = null): array
    {
        if ($problem = $this->keyError($key)) {
            return ['ok' => false, 'status' => 0, 'body' => $problem];
        }

        $length = strlen($contents);

        if ($length > self::MAX_FILE_BYTES) {
            return ['ok' => false, 'status' => 0, 'body' => 'File is larger than the 5 GB limit.'];
        }

        $mime = $mime ?: 'application/octet-stream';

        $ticket = $this->api('POST', '/storage/buckets/' . $this->bucketId() . '/upload-url', [
            'key'            => $key,
            'content_length' => $length,
            'content_type'   => $mime,
        ]);

        if (!$ticket['ok']) {
            return ['ok' => false, 'status' => $ticket['status'],
                    'body' => $ticket['error']['code'] . ': ' . $ticket['error']['message']];
        }

        $uploadUrl = $ticket['data']['upload_url'] ?? null;
        $headers   = (array) ($ticket['data']['headers'] ?? []);

        if (!$uploadUrl) {
            return ['ok' => false, 'status' => $ticket['status'], 'body' => 'No upload_url in the response.'];
        }

        try {
            // deliberately a bare client: no bearer token on the presigned PUT
            $put = Http::withHeaders($headers)->timeout(120)->withBody($contents, $mime)->put($uploadUrl);

            return ['ok' => $put->successful(), 'status' => $put->status(),
                    'body' => $put->successful() ? '' : mb_substr((string) $put->body(), 0, 300)];
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => 0, 'body' => $e->getMessage()];
        }
    }

    /** Short-lived (15 min) signed URL for a private file. */
    public function getDownloadUrl(string $key, bool $attachment = false): ?string
    {
        $r = $this->api('POST', '/storage/buckets/' . $this->bucketId() . '/download-url',
            array_filter(['key' => $key, 'attachment' => $attachment ?: null]));

        return $r['ok'] ? ($r['data']['download_url'] ?? null) : null;
    }

    /** Signed view URLs for many images/PDFs at once (max 60 per call). */
    public function viewUrls(array $keys): array
    {
        $out = [];

        foreach (array_chunk(array_values($keys), self::VIEW_URL_BATCH) as $chunk) {
            $r = $this->api('POST', '/storage/buckets/' . $this->bucketId() . '/view-urls', ['keys' => $chunk]);

            foreach ((array) ($r['data']['urls'] ?? []) as $row) {
                if (isset($row['key'])) {
                    $out[$row['key']] = $row['view_url'] ?? null;
                }
            }
        }

        return $out;
    }

    /** One page of the bucket listing. */
    public function listFiles(string $cursor = null, int $limit = 1000): array
    {
        $r = $this->api('GET', '/storage/buckets/' . $this->bucketId() . '/files',
            null, array_filter(['limit' => $limit, 'cursor' => $cursor]));

        if (!$r['ok']) {
            return ['files' => [], 'next_cursor' => null, 'total_bytes' => 0, 'error' => $r['error']];
        }

        return [
            'files'       => (array) ($r['data']['files'] ?? []),
            'next_cursor' => $r['data']['next_cursor'] ?? null,
            'total_bytes' => $r['data']['total_bytes'] ?? 0,
            'error'       => null,
        ];
    }

    /**
     * Every key in the bucket. Used once at the start of a migration so the run
     * can skip what is already there without one existence call per file.
     */
    public function allKeys(int $maxPages = 50): array
    {
        $keys = [];
        $cursor = null;

        for ($page = 0; $page < $maxPages; $page++) {
            $res = $this->listFiles($cursor);

            foreach ($res['files'] as $f) {
                if (isset($f['key'])) {
                    $keys[] = $f['key'];
                }
            }

            $cursor = $res['next_cursor'] ?? null;
            if (!$cursor) {
                break;
            }
        }

        return $keys;
    }

    public function fileExists(string $key): bool
    {
        return $this->getDownloadUrl($key) !== null;
    }

    public function deleteFile(string $key): bool
    {
        $r = $this->api('DELETE', '/storage/buckets/' . $this->bucketId() . '/files', null, ['key' => $key]);
        return $r['ok'];
    }

    /* ---------------------------------------------------------------
       Public addresses
       --------------------------------------------------------------- */

    /**
     * Permanent address of a file in a PUBLIC bucket. The docs give the shape as
     * <public_url>/<key>, so the bucket's own public_url is the source of truth;
     * MARVX_PUBLIC_URL only avoids a lookup on every request.
     */
    public function publicUrlBase(): ?string
    {
        if (filled($this->config['public_url'] ?? null)) {
            return rtrim($this->config['public_url'], '/');
        }

        $bucket = $this->bucket();
        return filled($bucket['public_url'] ?? null) ? rtrim($bucket['public_url'], '/') : null;
    }

    public function publicUrl(string $key): string
    {
        $encoded = collect(explode('/', ltrim($key, '/')))
            ->map(fn ($segment) => rawurlencode($segment))
            ->implode('/');

        return (string) $this->publicUrlBase() . '/' . $encoded;
    }

    /* ---------------------------------------------------------------
       Diagnostics
       --------------------------------------------------------------- */

    public function probe(): array
    {
        $out = ['token_ok' => false, 'bucket_found' => false, 'bucket_public' => false,
                'public_url' => null, 'upload' => null, 'readback' => null, 'messages' => []];

        $buckets = $this->api('GET', '/storage/buckets');

        if (!$buckets['ok']) {
            $out['messages'][] = $buckets['error']['code'] . ': ' . $buckets['error']['message'];
            if ($buckets['error']['required_scope']) {
                $out['messages'][] = 'Missing scope: ' . $buckets['error']['required_scope'];
            }
            return $out;
        }

        $out['token_ok'] = true;
        $bucket = $this->bucket();

        if (!$bucket) {
            $out['messages'][] = 'The token works, but no bucket matches MARVX_BUCKET_ID (' . $this->bucketId() . ').';
            return $out;
        }

        $out['bucket_found']  = true;
        $out['bucket_public'] = (bool) ($bucket['is_public'] ?? false);
        $out['public_url']    = $this->publicUrlBase();

        if (!$out['bucket_public']) {
            $out['messages'][] = 'The bucket is private, so the storefront cannot show its images. Use "Make bucket public" below.';
        }

        $key    = 'healthcheck/connection-' . time() . '.txt';
        $upload = $this->putFile($key, 'marvx connection test', 'text/plain');
        $out['upload'] = $upload;

        if (!$upload['ok']) {
            $out['messages'][] = 'Upload failed (HTTP ' . $upload['status'] . '): ' . $upload['body'];
            return $out;
        }

        if ($out['bucket_public'] && $out['public_url']) {
            try {
                $read = Http::timeout(20)->get($this->publicUrl($key));
                $out['readback'] = ['status' => $read->status(), 'ok' => $read->successful()];
                if (!$read->successful()) {
                    $out['messages'][] = 'Uploaded, but the public address returned HTTP ' . $read->status()
                        . '. Check MARVX_PUBLIC_URL matches the bucket public_url.';
                }
            } catch (\Throwable $e) {
                $out['messages'][] = 'Uploaded, but the public address could not be fetched: ' . $e->getMessage();
            }
        }

        $this->deleteFile($key);

        if (!$out['messages']) {
            $out['messages'][] = 'Connection, upload, public read and delete all working.';
        }

        return $out;
    }
}

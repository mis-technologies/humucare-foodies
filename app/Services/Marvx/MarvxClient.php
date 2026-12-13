<?php

namespace App\Services\Marvx;

use Illuminate\Support\Facades\Http;

/**
 * Thin client for the MarvX storage API.
 *
 * MarvX is NOT S3-compatible: it is a REST API with bearer-token auth, numeric
 * bucket ids and its own public URL scheme. Laravel's s3 driver cannot be
 * pointed at it by setting an endpoint, so storage access goes through here.
 *
 * Config lives in config/filesystems.php under the "marvx" disk.
 */
class MarvxClient
{
    protected array $config;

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

    /** Base request with auth applied. Paths are relative to the API root. */
    protected function request(string $method, string $path, array $body = null)
    {
        $base = rtrim($this->config['base_uri'] ?? '', '/');

        $req = Http::withToken($this->config['token'] ?? '')
            ->acceptJson()
            ->timeout(30);

        return $req->send($method, $base . '/' . ltrim($path, '/'), array_filter([
            'json' => $body,
        ]));
    }

    /* ---------------------------------------------------------------
       Bucket endpoints — exactly as documented
       --------------------------------------------------------------- */

    public function listBuckets(): array
    {
        $r = $this->request('GET', '/storage/buckets');
        return $r->successful() ? (array) $r->json() : [];
    }

    public function createBucket(string $name, bool $isPublic = false): ?array
    {
        $body = ['name' => $name, 'is_public' => $isPublic];

        // only needed when the token is a personal one
        if (filled($this->config['org_id'] ?? null)) {
            $body['org_id'] = $this->config['org_id'];
        }

        $r = $this->request('POST', '/storage/buckets', $body);
        return $r->successful() ? (array) $r->json() : null;
    }

    public function setBucketPublic(string $bucketId, bool $isPublic = true): ?array
    {
        $r = $this->request('PATCH', '/storage/buckets/' . $bucketId, ['is_public' => $isPublic]);
        return $r->successful() ? (array) $r->json() : null;
    }

    public function deleteBucket(string $bucketId): bool
    {
        return $this->request('DELETE', '/storage/buckets/' . $bucketId)->successful();
    }

    /* ---------------------------------------------------------------
       File endpoints

       The bucket endpoints and the public URL scheme above come straight from
       the MarvX docs. The file endpoints were NOT in the documentation supplied,
       which only said "use this ID in the file endpoints", so the request shape
       below follows the documented bucket pattern
       (/storage/buckets/{id}/...) and is kept in these three methods and the
       two config keys so a correction is a config change, not a code change.

       probe() on the admin screen performs a real upload and reports the exact
       status and body, which is how a wrong shape shows itself immediately.
       --------------------------------------------------------------- */

    protected function filesPath(string $key = null): string
    {
        $template = $this->config['files_path'] ?? '/storage/buckets/{bucket}/files';
        $path     = str_replace('{bucket}', (string) $this->bucketId(), $template);

        return $key === null ? $path : $path . '/' . ltrim($key, '/');
    }

    /**
     * Upload one object. Returns [ok, status, body] so callers can log the real
     * reason a file did not move rather than a bare false.
     */
    public function putFile(string $key, string $contents, string $mime = null): array
    {
        $base = rtrim($this->config['base_uri'] ?? '', '/');
        $url  = $base . $this->filesPath();

        try {
            $response = Http::withToken($this->config['token'] ?? '')
                ->timeout(60)
                ->attach('file', $contents, basename($key), array_filter([
                    'Content-Type' => $mime,
                ]))
                ->post($url, array_filter([
                    'key'          => $key,
                    'content_type' => $mime,
                ]));

            return [
                'ok'     => $response->successful(),
                'status' => $response->status(),
                'body'   => mb_substr((string) $response->body(), 0, 400),
            ];
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => 0, 'body' => $e->getMessage()];
        }
    }

    public function fileExists(string $key): bool
    {
        try {
            $base = rtrim($this->config['base_uri'] ?? '', '/');
            return Http::withToken($this->config['token'] ?? '')
                ->timeout(20)
                ->head($base . $this->filesPath($key))
                ->successful();
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function deleteFile(string $key): bool
    {
        try {
            return $this->request('DELETE', $this->filesPath($key))->successful();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Verify the connection end to end: the token can list buckets (documented),
     * the configured bucket exists and is public, and a real file can be
     * uploaded and then read back from its public URL.
     */
    public function probe(): array
    {
        $out = [
            'token_ok'     => false,
            'bucket_found' => false,
            'bucket_public'=> false,
            'public_url'   => $this->config['public_url'] ?? null,
            'upload'       => null,
            'readback'     => null,
            'messages'     => [],
        ];

        try {
            $buckets = $this->listBuckets();
        } catch (\Throwable $e) {
            $out['messages'][] = 'Could not reach the API: ' . $e->getMessage();
            return $out;
        }

        $out['token_ok'] = is_array($buckets);

        foreach ($buckets as $b) {
            if ((string) ($b['id'] ?? '') === (string) $this->bucketId()) {
                $out['bucket_found']  = true;
                $out['bucket_public'] = (bool) ($b['is_public'] ?? false);
                if (blank($out['public_url'])) {
                    $out['public_url'] = $b['public_url'] ?? null;
                }
            }
        }

        if (!$out['bucket_found']) {
            $out['messages'][] = 'The token works, but no bucket matches MARVX_BUCKET_ID.';
            return $out;
        }

        if (!$out['bucket_public']) {
            $out['messages'][] = 'The bucket is private, so the storefront could not display its files. Make it public in MarvX, or via the button below.';
        }

        $key    = 'healthcheck/connection-' . time() . '.txt';
        $upload = $this->putFile($key, 'marvx connection test', 'text/plain');
        $out['upload'] = $upload;

        if (!$upload['ok']) {
            $out['messages'][] = 'Upload failed (HTTP ' . $upload['status'] . '). If the API returned 404, the file endpoint path differs from the assumed one — send the file-endpoint docs and it is a one-line config change.';
            return $out;
        }

        if (filled($out['public_url'])) {
            try {
                $read = Http::timeout(20)->get($this->publicUrl($key));
                $out['readback'] = ['status' => $read->status(), 'ok' => $read->successful()];
                if (!$read->successful()) {
                    $out['messages'][] = 'Uploaded, but reading it back from the public URL returned HTTP ' . $read->status() . '.';
                }
            } catch (\Throwable $e) {
                $out['messages'][] = 'Uploaded, but the public URL could not be fetched: ' . $e->getMessage();
            }
        }

        $this->deleteFile($key);

        return $out;
    }

    /* ---------------------------------------------------------------
       Public URL — exactly as documented:
         https://files.marvx.io/{bucket_id}/{key}
       with every path segment URL-encoded (a space becomes %20).
       --------------------------------------------------------------- */

    public function publicUrl(string $key): string
    {
        $base = rtrim($this->config['public_url'] ?? '', '/');

        $encoded = collect(explode('/', ltrim($key, '/')))
            ->map(fn ($segment) => rawurlencode($segment))
            ->implode('/');

        return $base . '/' . $encoded;
    }
}

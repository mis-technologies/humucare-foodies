<?php

namespace App\Services\Marvx;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every object key the application actually references, read from the database.
 *
 * This exists because the S3 bucket allows public reads but not public listing
 * (a GET on ?list-type=2 returns 403), which is the normal configuration — so
 * without AWS credentials there is no way to enumerate the bucket. The database
 * already knows every key the app stores, so it is used as the index instead.
 *
 * It is also more accurate than a bucket listing: it returns only files the site
 * still uses, skipping orphans left behind by deletes and re-uploads.
 */
class StorageKeyCollector
{
    /** [table, column, path prefix] for the plain "one image column" cases. */
    protected array $simple = [
        ['products',          'image', 'assets/images/product'],
        ['product_galleries', 'image', 'assets/images/product/gallery'],
        ['categories',        'image', 'assets/images/category'],
        ['sub_categories',    'image', 'assets/images/category'],
        ['brands',            'image', 'assets/images/brand'],
        ['gateways',          'image', 'assets/images/gateway'],
        ['withdraw_methods',  'image', 'assets/images/withdraw/method'],
        ['languages',         'image', 'assets/images/lang'],
        ['extensions',        'image', 'assets/images/extensions'],
        ['users',             'image', 'assets/images/user/profile'],
        ['admins',            'image', 'assets/admin/images/profile'],
        ['products',          'digi_file', 'assets/digitalItem'],
    ];

    public function collect(): array
    {
        $keys = [];

        foreach ($this->simple as [$table, $column, $prefix]) {
            foreach ($this->column($table, $column) as $value) {
                $keys[] = $prefix . '/' . $value;
            }
        }

        // product thumbnails live beside the original with a thumb_ prefix
        foreach ($this->column('products', 'image') as $value) {
            $keys[] = 'assets/images/product/thumb_' . $value;
        }

        $keys = array_merge($keys, $this->frontendKeys(), $this->brandKeys(), $this->ticketKeys());

        // normalise and drop anything that is not a real filename
        $keys = array_values(array_unique(array_filter($keys, function ($k) {
            $base = basename($k);
            return $base !== '' && str_contains($base, '.');
        })));

        sort($keys);

        return $keys;
    }

    protected function column(string $table, string $column): array
    {
        if (!Schema::hasTable($table) || !Schema::hasColumn($table, $column)) {
            return [];
        }

        return DB::table($table)
            ->whereNotNull($column)
            ->where($column, '!=', '')
            ->pluck($column)
            ->map(fn ($v) => ltrim((string) $v, '/'))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /** Images stored inside the frontends JSON blob, keyed by section. */
    protected function frontendKeys(): array
    {
        if (!Schema::hasTable('frontends')) {
            return [];
        }

        $keys = [];

        foreach (DB::table('frontends')->get(['data_keys', 'data_values']) as $row) {
            $values = json_decode($row->data_values ?? '', true);

            if (!is_array($values)) {
                continue;
            }

            // "banner.element" -> assets/images/frontend/banner
            $section = explode('.', (string) $row->data_keys)[0] ?? null;

            if (!$section) {
                continue;
            }

            foreach ($values as $field => $value) {
                if (is_string($value) && $value !== '' && str_contains(basename($value), '.')
                    && preg_match('/image|photo|picture|video|file/i', $field)) {
                    $keys[] = 'assets/images/frontend/' . $section . '/' . ltrim($value, '/');
                }
            }

            // the home-page clip is stored outside the images tree
            if (!empty($values['video']) && is_string($values['video'])) {
                $keys[] = 'assets/frontend/video/' . ltrim($values['video'], '/');
            }
        }

        return $keys;
    }

    /** Fixed-name brand assets, which have no database row of their own. */
    protected function brandKeys(): array
    {
        return [
            'assets/images/logoIcon/logo.png',
            'assets/images/logoIcon/favicon.png',
        ];
    }

    protected function ticketKeys(): array
    {
        if (!Schema::hasTable('support_attachments')) {
            return [];
        }

        return DB::table('support_attachments')
            ->whereNotNull('attachment')
            ->pluck('attachment')
            ->map(fn ($v) => 'assets/support/' . ltrim((string) $v, '/'))
            ->all();
    }
}

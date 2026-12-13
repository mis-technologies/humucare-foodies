<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application. Just store away!
    |
    */

    'default' => env('FILESYSTEM_DRIVER', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Here you may configure as many filesystem "disks" as you wish, and you
    | may even configure multiple disks of the same driver. Defaults have
    | been setup for each driver as an example of the required options.
    |
    | Supported Drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app'),
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => env('APP_URL').'/storage',
            'visibility' => 'public',
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
        ],

        /*
         * MarvX object storage. Not an S3-compatible endpoint — it has its own
         * REST API and bearer-token auth — so it is served by App\Services\Marvx
         * rather than Laravel's s3 driver.
         *
         * public_url is the bucket's own address, which MarvX returns when the
         * bucket is made public, e.g. https://files.marvx.io/<bucket-id>/
         */
        'marvx' => [
            'driver'     => 'marvx',
            'base_uri'   => env('MARVX_API_URL', 'https://api.marvx.io/v1'),
            'token'      => env('MARVX_TOKEN'),
            'bucket'     => env('MARVX_BUCKET_ID'),
            'public_url' => env('MARVX_PUBLIC_URL'),
            'org_id'     => env('MARVX_ORG_ID'),
            // file endpoint path; {bucket} is substituted. Overridable
            // because the supplied docs covered buckets only.
            'files_path' => env('MARVX_FILES_PATH', '/storage/buckets/{bucket}/files'),
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];

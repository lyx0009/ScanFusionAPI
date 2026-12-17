<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('storage:check', function () {
    $disk = config('filesystems.uploads_disk');
    $this->info("Uploads disk: {$disk}");

    $driver = config("filesystems.disks.{$disk}.driver");
    $this->line("Driver: {$driver}");

    if ($disk === 'b2') {
        $bucket = config('filesystems.disks.b2.bucket');
        $endpoint = config('filesystems.disks.b2.endpoint');
        $this->line('Bucket: '.($bucket ?: '(not set)'));
        $this->line('Endpoint: '.($endpoint ?: '(not set)'));

        if (! $bucket || ! $endpoint) {
            $this->error('B2_BUCKET_NAME and B2_ENDPOINT must be set before using the B2 disk.');

            return 1;
        }
    }

    $path = 'healthcheck/storage-check-'.now()->format('YmdHis').'.txt';

    try {
        Storage::disk($disk)->put($path, 'scanfusion storage check');
        $contents = Storage::disk($disk)->get($path);
        Storage::disk($disk)->delete($path);

        if ($contents !== 'scanfusion storage check') {
            $this->error('Round-trip failed: content did not match.');

            return 1;
        }

        $this->info('Storage round-trip OK (write, read, delete).');

        return 0;
    } catch (Throwable $e) {
        $this->error('Storage check failed: '.$e->getMessage());

        return 1;
    }
})->purpose('Verify the configured uploads disk (local or Backblaze B2) works');

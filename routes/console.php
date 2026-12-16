<?php

declare(strict_types=1);

use App\Infrastructure\Storage\SignedUploadService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('deploypilot:purge-quarantine', function (SignedUploadService $uploadService): void {
    $purged = $uploadService->purgeExpiredQuarantineFiles();
    $this->info("Purged {$purged} expired quarantine upload(s).");
})->purpose('Safely delete expired quarantine uploads according to retention policy');

Schedule::command('deploypilot:purge-quarantine')->hourly();

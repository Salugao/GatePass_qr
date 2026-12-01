<?php

use App\Services\DatabaseBackupService;
use App\Services\OccupancyService;
use App\Services\VisitorRegistrationService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::call(fn (VisitorRegistrationService $registrations) => $registrations->archiveStalePending())
    ->everyMinute()
    ->name('expire-pending-visitor-registrations')
    ->withoutOverlapping();

Schedule::call(fn (DatabaseBackupService $backups) => $backups->create())
    ->dailyAt('00:00')
    ->name('daily-gatepass-database-backup')
    ->withoutOverlapping();

Schedule::call(fn (OccupancyService $occupancy) => $occupancy->checkClosing())
    ->everyMinute()
    ->name('campus-occupancy-closing-audit')
    ->withoutOverlapping();

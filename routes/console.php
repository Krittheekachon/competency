<?php

use App\Services\NotificationDigestService;
use App\Services\AssessmentRoundClosureService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('assessments:close-expired-rounds', function (AssessmentRoundClosureService $closure) {
    $this->info('ปิดรอบการประเมินที่หมดเวลาแล้ว '.$closure->closeExpired().' รอบ');
})->purpose('Close assessment rounds after their inclusive reviewer deadline');

Schedule::command('assessments:close-expired-rounds')->everyMinute();

Schedule::call(fn () => app(NotificationDigestService::class)->sendHourlyDigest())
    ->name('notifications.hourly-digest')
    ->timezone('Asia/Bangkok')
    ->hourly();

Schedule::call(fn () => app(NotificationDigestService::class)->sendDailyDigest())
    ->name('notifications.daily-digest')
    ->timezone('Asia/Bangkok')
    ->dailyAt('09:00');

<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// PB011: sinkronisasi harian data kerentanan CISA KEV & NVD.
// Lokal: "php artisan schedule:work"; server: cron "php artisan schedule:run" tiap menit.
Schedule::command('vulnerabilities:sync')
    ->dailyAt(config('vulnerabilities.schedule_at', '02:00'))
    ->withoutOverlapping(120)
    ->onOneServer();

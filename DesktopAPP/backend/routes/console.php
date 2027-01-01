<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// The server's app timezone is UTC, but 5 PM/9 PM are meant as India time —
// without ->timezone() here, dailyAt('17:00') fires at 5 PM UTC (10:30 PM IST).
Schedule::command('report:daily-summary --slot=afternoon')->dailyAt('17:00')->timezone('Asia/Kolkata');
Schedule::command('report:daily-summary --slot=night')->dailyAt('21:00')->timezone('Asia/Kolkata');

Schedule::command('report:emi-due-reminder')->dailyAt('10:00')->timezone('Asia/Kolkata');
Schedule::command('report:emi-due-reminder')->dailyAt('14:00')->timezone('Asia/Kolkata');

// Repair status list: only twice in the day (12 PM and 3 PM India time).
Schedule::command('report:repair-status-reminder')->dailyAt('12:00')->timezone('Asia/Kolkata');
Schedule::command('report:repair-status-reminder')->dailyAt('15:00')->timezone('Asia/Kolkata');

Schedule::command('report:promise-to-pay-reminder')->dailyAt('10:00')->timezone('Asia/Kolkata');

Schedule::command('report:pending-balance-group-summary')->dailyAt('09:00')->timezone('Asia/Kolkata');

// Full restorable database backup to the Telegram channel, every night.
Schedule::command('backup:database')->dailyAt('23:00')->timezone('Asia/Kolkata')->withoutOverlapping(30);
// ...and every hour through the shop day, but only when something changed since the
// last backup — so a lost day never costs more than an hour of entries.
Schedule::command('backup:database --if-changed')->hourly()->between('9:00', '22:00')
    ->timezone('Asia/Kolkata')->withoutOverlapping(30);

// Activity logs are kept for a rolling 6-month window.
Schedule::command('activitylogs:prune')->dailyAt('03:00')->timezone('Asia/Kolkata');

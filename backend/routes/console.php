<?php

use App\Console\Commands\SendPromiseReminders;
use App\Console\Commands\SendSubscriptionReminders;
use App\Console\Commands\SendSupplierDocumentAlerts;
use App\Console\Commands\SendVehicleDocumentAlerts;
use App\Console\Commands\SendWeeklyReport;
use App\Console\Commands\TransitionExpiredSubscriptions;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// ── Jobs that send no SMS ───────────────────────────────────────────────────

// Subscription state machine — runs just after midnight so status is correct
// before any user traffic hits the subscription gate.
Schedule::command(TransitionExpiredSubscriptions::class)
    ->dailyAt('00:05')
    ->withoutOverlapping()
    ->runInBackground();

// Vehicle insurance / licence expiry alerts (in-app notices) — daily, once a
// document reaches 30, 14 or 7 days before expiry, or expires.
Schedule::command(SendVehicleDocumentAlerts::class)
    ->dailyAt('07:30')
    ->withoutOverlapping()
    ->runInBackground();

// Supplier document expiry alerts (tax clearance, licence, contract) — daily, in-app only.
Schedule::command(SendSupplierDocumentAlerts::class)
    ->dailyAt('07:40')
    ->withoutOverlapping()
    ->runInBackground();

// ── Jobs that send SMS ──────────────────────────────────────────────────────
//
// Held back behind their own switch, separate from SMS_ENABLED (which the live
// app uses for absence alerts and receipts). The scheduler only picks these up
// when SMS_SCHEDULED_ENABLED=true, so they can be turned on deliberately once the
// non-SMS jobs have been watched for a day. Default: off.
if (config('sms.scheduled_enabled')) {
    // Promise reminders — daily at 07:00. Day-before: guardian SMS. On-the-day: accountant SMS.
    Schedule::command(SendPromiseReminders::class)
        ->dailyAt('07:00')
        ->withoutOverlapping()
        ->runInBackground();

    // Subscription reminders — 7 / 3 / 1 day before expiry, grace warning, on-the-day expiry
    Schedule::command(SendSubscriptionReminders::class)
        ->dailyAt('08:00')
        ->withoutOverlapping()
        ->runInBackground();

    // Weekly fee-collection summary — every Monday at 08:00
    Schedule::command(SendWeeklyReport::class)
        ->weekly()
        ->mondays()
        ->at('08:00')
        ->withoutOverlapping()
        ->runInBackground();
}

<?php

namespace App\Console\Commands;

use App\Models\PaymentPromise;
use App\Models\School;
use App\Models\User;
use App\Services\Sms\SmsService;
use App\Services\Sms\SmsTemplates;
use App\Services\TenancyManager;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class SendPromiseReminders extends Command
{
    protected $signature = 'promises:send-reminders';

    protected $description = 'Send SMS reminders for payment promises: guardian day-before, accountant on the day';

    private int $dayBeforeCount = 0;

    private int $onDayCount = 0;

    public function handle(SmsService $sms, TenancyManager $tenancy): void
    {
        // Payment promises made by a provisioned school live in that school's own
        // tenant database, invisible to the central connection — this used to only
        // ever check the central database, so promise reminders never fired for
        // any tenant-provisioned school.
        $this->processConnection($sms); // central schools

        foreach (School::where('is_provisioned', true)->get() as $school) {
            try {
                $tenancy->initialize($school);
                $this->processConnection($sms);
            } catch (\Throwable $e) {
                Log::warning('[PromiseReminder] '.$school->name.': '.$e->getMessage());
                $this->warn("  [{$school->name}] skipped: {$e->getMessage()}");
            } finally {
                $tenancy->end();
            }
        }

        $this->info("Done. Day-before: {$this->dayBeforeCount}, On-day: {$this->onDayCount}");
    }

    /** Runs against whichever connection is currently active (central, or one tenant). */
    private function processConnection(SmsService $sms): void
    {
        $today = now()->toDateString();
        $tomorrow = now()->addDay()->toDateString();

        // ── 1. Day-before reminder → guardian ──────────────────────────────────
        $dayBefore = PaymentPromise::with(['student', 'guardian', 'invoice'])
            ->where('status', 'pending')
            ->where('promised_date', $tomorrow)
            ->where('reminder_sent_day_before', false)
            ->get();
        $this->dayBeforeCount += $dayBefore->count();

        foreach ($dayBefore as $promise) {
            $guardian = $promise->guardian;
            $phone = $guardian?->phone ?? $promise->student->guardians()
                ->wherePivot('is_primary', true)->first()?->phone;

            if (! $phone) {
                $this->warn("Promise #{$promise->id}: no guardian phone -- skipped day-before SMS.");

                continue;
            }

            $message = SmsTemplates::promiseReminderGuardian($promise);
            $ok = $sms->send($phone, $message);
            $promise->update(['reminder_sent_day_before' => true]);

            $this->line($ok
                ? "[OK] Day-before SMS sent to {$phone} (Promise #{$promise->id})"
                : "[FAIL] Day-before SMS FAILED to {$phone} (Promise #{$promise->id})"
            );

            Log::info('[PromiseReminder] day-before', ['promise_id' => $promise->id, 'phone' => $phone, 'ok' => $ok]);
        }

        // ── 2. On-the-day reminder → accountant ─────────────────────────────────
        $onDay = PaymentPromise::with(['student', 'guardian', 'invoice', 'recordedBy'])
            ->where('status', 'pending')
            ->where('promised_date', $today)
            ->where('reminder_sent_on_day', false)
            ->get();
        $this->onDayCount += $onDay->count();

        foreach ($onDay as $promise) {
            $accountant = $promise->recordedBy;
            $phone = $accountant?->phone;

            // Fallback: any active accountant/owner at the student's school. In
            // tenant mode users/enrollments carry no school_id — the whole
            // connection already is that one school, so the filter is skipped.
            if (! $phone) {
                $schoolId = app()->bound('tenancy.initialized') ? null : $promise->student->currentEnrollment?->school_id;
                $phone = User::whereHas('roles', fn ($r) => $r->whereIn('name', ['accountant', 'admin']))
                    ->when($schoolId, fn ($q) => $q->where('school_id', $schoolId))
                    ->whereNotNull('phone')
                    ->value('phone');
            }

            $schoolName = $promise->student->currentEnrollment?->school?->name
                ?? (app()->bound('tenancy.school') ? app('tenancy.school')->name : 'Shule');
            $message = SmsTemplates::promiseReminderAccountant($promise, $schoolName);

            if ($phone) {
                $ok = $sms->send($phone, $message);
                $this->line($ok
                    ? "[OK] On-day SMS sent to accountant {$phone} (Promise #{$promise->id})"
                    : "[FAIL] On-day SMS FAILED to {$phone} (Promise #{$promise->id})"
                );
                Log::info('[PromiseReminder] on-day', ['promise_id' => $promise->id, 'phone' => $phone, 'ok' => $ok]);
            } else {
                $this->warn("Promise #{$promise->id}: no accountant phone -- skipped on-day SMS.");
            }

            // Always mark as sent so we don't retry endlessly
            $promise->update(['reminder_sent_on_day' => true]);
        }
    }
}

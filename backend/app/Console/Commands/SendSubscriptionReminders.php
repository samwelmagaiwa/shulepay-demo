<?php

namespace App\Console\Commands;

use App\Models\School;
use App\Models\Subscription;
use App\Services\Sms\SmsService;
use App\Services\TenancyManager;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Sends SMS reminders for subscriptions expiring soon and notifies schools
 * that expired today.
 *
 * Runs daily at 08:00 (see routes/console.php).
 *
 * Coverage:
 *  - 7 / 3 / 1 days before trial_ends_at   (status = trial)
 *  - 7 / 3 / 1 days before expires_at      (status = active)
 *  - 1 day  before grace_ends_at            (status = grace)
 *  - On-the-day expiry for both trial and active
 */
class SendSubscriptionReminders extends Command
{
    protected $signature = 'subscription:reminders {--dry-run : Log only, do not send SMS}';

    protected $description = 'Send SMS subscription reminders to schools';

    private SmsService $sms;

    private TenancyManager $tenancy;

    private bool $dry;

    public function handle(SmsService $sms, TenancyManager $tenancy): int
    {
        $this->sms = $sms;
        $this->tenancy = $tenancy;
        $this->dry = (bool) $this->option('dry-run');

        $now = now();

        // ── Upcoming expiry reminders ─────────────────────────────────────────
        foreach ([7, 3, 1] as $days) {
            $windowStart = $now->copy()->addDays($days)->startOfDay();
            $windowEnd = $now->copy()->addDays($days)->endOfDay();

            // Trials expiring in exactly $days days
            Subscription::on('mysql')
                ->where('status', 'trial')
                ->whereBetween('trial_ends_at', [$windowStart, $windowEnd])
                ->with('school')
                ->each(fn ($sub) => $this->sendUpcomingReminder($sub, $days, 'trial'));

            // Active subscriptions expiring in exactly $days days
            Subscription::on('mysql')
                ->where('status', 'active')
                ->whereBetween('expires_at', [$windowStart, $windowEnd])
                ->with('school')
                ->each(fn ($sub) => $this->sendUpcomingReminder($sub, $days, 'active'));
        }

        // ── Grace period ending tomorrow ──────────────────────────────────────
        $graceWindow = [$now->copy()->addDay()->startOfDay(), $now->copy()->addDay()->endOfDay()];
        Subscription::on('mysql')
            ->where('status', 'grace')
            ->whereBetween('grace_ends_at', $graceWindow)
            ->with('school')
            ->each(fn ($sub) => $this->sendGraceWarning($sub));

        // ── Expired today (trial) ─────────────────────────────────────────────
        Subscription::on('mysql')
            ->where('status', 'suspended')          // transition ran first at 00:05
            ->where('trial_ends_at', '>=', $now->copy()->startOfDay())
            ->where('trial_ends_at', '<=', $now->copy()->endOfDay())
            ->with('school')
            ->each(fn ($sub) => $this->sendExpiredToday($sub, 'trial'));

        // ── Expired today (active → now in grace) ────────────────────────────
        Subscription::on('mysql')
            ->where('status', 'grace')
            ->where('expires_at', '>=', $now->copy()->startOfDay())
            ->where('expires_at', '<=', $now->copy()->endOfDay())
            ->with('school')
            ->each(fn ($sub) => $this->sendExpiredToday($sub, 'active'));

        return Command::SUCCESS;
    }

    // ── Message senders ───────────────────────────────────────────────────────

    private function sendUpcomingReminder(Subscription $sub, int $days, string $type): void
    {
        $school = $sub->school;
        if (! $school) {
            return;
        }

        $phone = $this->resolvePhone($school);
        if (! $phone) {
            Log::info("[SubscriptionReminder] No phone for school {$school->id} ({$school->name})");

            return;
        }

        $endDate = ($type === 'trial' ? $sub->trial_ends_at : $sub->expires_at)?->format('d M Y');
        $dayWord = $days === 1 ? 'siku 1 imebaki' : "siku {$days} zimebaki";
        $typeLabel = $type === 'trial' ? 'Trial' : 'Subscription';

        $message = "{$typeLabel} ya {$school->name} kwenye ShulePay inaisha tarehe {$endDate} ({$dayWord}). "
            .'Wasiliana nasi kulipa na kuendelea. Simu: 0700-000-000';

        $this->send($phone, $message, "{$days}-day reminder", $school->name);
    }

    private function sendGraceWarning(Subscription $sub): void
    {
        $school = $sub->school;
        if (! $school) {
            return;
        }

        $phone = $this->resolvePhone($school);
        if (! $phone) {
            return;
        }

        $graceEnd = $sub->grace_ends_at?->format('d M Y');

        $message = "ShulePay: Muda wa neema wa {$school->name} unaisha kesho ({$graceEnd}). "
            .'Lipa sasa ili kuzuia kufungiwa. Simu: 0700-000-000';

        $this->send($phone, $message, 'grace-ending-tomorrow', $school->name);
    }

    private function sendExpiredToday(Subscription $sub, string $type): void
    {
        $school = $sub->school;
        if (! $school) {
            return;
        }

        $phone = $this->resolvePhone($school);
        if (! $phone) {
            return;
        }

        $message = $type === 'trial'
            ? "ShulePay: Trial ya {$school->name} imekwisha leo. Akaunti imefungwa. Lipa sasa kuendelea. Simu: 0700-000-000"
            : "ShulePay: Subscription ya {$school->name} imekwisha leo. Una siku 7 za neema. Lipa haraka. Simu: 0700-000-000";

        $this->send($phone, $message, 'expired-today', $school->name);
    }

    // ── Infrastructure ────────────────────────────────────────────────────────

    private function send(string $phone, string $message, string $event, string $schoolName): void
    {
        if ($this->dry) {
            $this->line("[DRY-RUN] [{$event}] → {$schoolName} ({$phone}): {$message}");

            return;
        }

        $sent = $this->sms->platform()->send($phone, $message);

        Log::info(
            '[SubscriptionReminder] '.$event.' '.($sent ? 'sent' : 'FAILED'),
            ['school' => $schoolName, 'phone' => $phone],
        );
    }

    /**
     * Resolve the primary admin phone from the school's own tenant database.
     *
     * Uses TenancyManager to properly switch the DB connection before querying,
     * then restores it — this is the fix for the bug where all schools were
     * queried against the same (last-initialized) tenant connection.
     */
    private function resolvePhone(School $school): ?string
    {
        if (! $school->database) {
            return null;
        }

        try {
            $this->tenancy->initialize($school);

            $user = DB::connection('tenant')
                ->table('users')
                ->where('school_id', $school->id)
                ->whereNotNull('phone')
                ->where('phone', '!=', '')
                ->orderBy('id')
                ->first(['phone']);

            return $user?->phone ?? null;
        } catch (\Throwable $e) {
            Log::warning("[SubscriptionReminder] Phone lookup failed for school {$school->id}: {$e->getMessage()}");

            return null;
        } finally {
            $this->tenancy->end();
        }
    }
}

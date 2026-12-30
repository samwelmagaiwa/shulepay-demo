<?php

namespace App\Console\Commands;

use App\Models\Subscription;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Drives the subscription state machine forward every time it runs.
 *
 * Transitions (in order, so a record only moves one step per run):
 *   trial  + trial_ends_at  in the past → suspended
 *   active + expires_at     in the past → grace   (sets grace_ends_at = now + 7 days)
 *   grace  + grace_ends_at  in the past → suspended
 *
 * Scheduled daily at 00:05 so it runs just after midnight before any
 * user traffic hits the subscription gate.
 */
class TransitionExpiredSubscriptions extends Command
{
    protected $signature = 'subscription:transition {--dry-run : Print counts only, make no changes}';

    protected $description = 'Advance expired subscriptions to their next status (trial→suspended, active→grace, grace→suspended)';

    private const GRACE_DAYS = 7;

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $now = now();

        // ── 1. trial → suspended ──────────────────────────────────────────────
        $expiredTrials = Subscription::on('mysql')
            ->expiredTrials()
            ->lockForUpdate()
            ->get();

        $this->transition(
            subscriptions : $expiredTrials,
            toStatus       : 'suspended',
            dry            : $dry,
            label          : 'trial → suspended',
        );

        // ── 2. active → grace ─────────────────────────────────────────────────
        $expiredActive = Subscription::on('mysql')
            ->expiredActive()
            ->lockForUpdate()
            ->get();

        $graceEndsAt = $now->copy()->addDays(self::GRACE_DAYS);

        $this->transition(
            subscriptions : $expiredActive,
            toStatus       : 'grace',
            dry            : $dry,
            label          : 'active → grace',
            extra          : ['grace_ends_at' => $graceEndsAt],
        );

        // ── 3. grace → suspended ─────────────────────────────────────────────
        $expiredGrace = Subscription::on('mysql')
            ->graceExpired()
            ->lockForUpdate()
            ->get();

        $this->transition(
            subscriptions : $expiredGrace,
            toStatus       : 'suspended',
            dry            : $dry,
            label          : 'grace → suspended',
            extra          : ['grace_ends_at' => null],
        );

        return Command::SUCCESS;
    }

    private function transition(
        Collection $subscriptions,
        string $toStatus,
        bool $dry,
        string $label,
        array $extra = [],
    ): void {
        if ($subscriptions->isEmpty()) {
            return;
        }

        $ids = $subscriptions->pluck('id')->all();

        $this->line(sprintf(
            '[%s] %s: %d school(s) — IDs: %s',
            $label, $dry ? 'DRY RUN' : 'transitioning', count($ids), implode(', ', $ids),
        ));

        if ($dry) {
            return;
        }

        DB::connection('mysql')->transaction(function () use ($ids, $toStatus, $extra) {
            Subscription::on('mysql')
                ->whereIn('id', $ids)
                ->update(array_merge(['status' => $toStatus], $extra));
        });

        Log::info('[SubscriptionTransition] '.$toStatus, [
            'count' => count($ids),
            'school_ids' => $subscriptions->pluck('school_id')->all(),
        ]);
    }
}

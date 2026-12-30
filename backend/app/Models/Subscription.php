<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Subscription extends Model
{
    protected $connection = 'mysql';

    protected $fillable = [
        'school_id', 'plan', 'status',
        'trial_ends_at', 'starts_at', 'expires_at', 'grace_ends_at',
        'currency', 'amount_cents', 'payment_reference', 'meta',
    ];

    protected $casts = [
        'trial_ends_at' => 'datetime',
        'starts_at' => 'datetime',
        'expires_at' => 'datetime',
        'grace_ends_at' => 'datetime',
        'meta' => 'array',
    ];

    // ── Relations ────────────────────────────────────────────────────────────

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SubscriptionPayment::class, 'school_id', 'school_id');
    }

    // ── Scopes ───────────────────────────────────────────────────────────────

    public function scopeActive(Builder $q): void
    {
        $q->whereIn('status', ['trial', 'active', 'grace']);
    }

    public function scopeExpiredTrials(Builder $q): void
    {
        $q->where('status', 'trial')->where('trial_ends_at', '<', now());
    }

    public function scopeExpiredActive(Builder $q): void
    {
        $q->where('status', 'active')->where('expires_at', '<', now());
    }

    public function scopeGraceExpired(Builder $q): void
    {
        $q->where('status', 'grace')->where('grace_ends_at', '<', now());
    }

    /** Subscriptions expiring within $days days (for reminders). */
    public function scopeExpiringWithinDays(Builder $q, int $days): void
    {
        $now = now();
        $q->where(function (Builder $inner) use ($now, $days) {
            $inner->where(function (Builder $i) use ($now, $days) {
                $i->where('status', 'trial')
                    ->whereBetween('trial_ends_at', [$now, $now->copy()->addDays($days)]);
            })->orWhere(function (Builder $i) use ($now, $days) {
                $i->where('status', 'active')
                    ->whereBetween('expires_at', [$now, $now->copy()->addDays($days)]);
            });
        });
    }

    // ── Computed helpers ─────────────────────────────────────────────────────

    public function isActive(): bool
    {
        $now = now();

        return match ($this->status) {
            'trial' => $this->trial_ends_at && $now->isBefore($this->trial_ends_at),
            'active' => $this->expires_at && $now->isBefore($this->expires_at),
            'grace' => $this->grace_ends_at && $now->isBefore($this->grace_ends_at),
            default => false,
        };
    }

    /** Days remaining in the current active period. Null if not in a timed state. */
    public function daysLeft(): ?int
    {
        $now = now();

        $end = match ($this->status) {
            'trial' => $this->trial_ends_at,
            'active' => $this->expires_at,
            'grace' => $this->grace_ends_at,
            default => null,
        };

        if (! $end) {
            return null;
        }

        return max(0, (int) $now->diffInDays($end, false));
    }

    /** The timestamp this period ends (whichever date is authoritative). */
    public function periodEndsAt(): ?Carbon
    {
        return match ($this->status) {
            'trial' => $this->trial_ends_at,
            'active' => $this->expires_at,
            'grace' => $this->grace_ends_at,
            default => null,
        };
    }

    /**
     * Whether this subscription is in a warning window — active or trial,
     * with fewer than $thresholdDays remaining.
     */
    public function isExpiringSoon(int $thresholdDays = 7): bool
    {
        if (! $this->isActive()) {
            return false;
        }
        $left = $this->daysLeft();

        return $left !== null && $left <= $thresholdDays;
    }

    /**
     * First 30 days of a paid subscription: all features unlocked regardless of plan.
     * Applies to basic and pro only (enterprise already has everything).
     * Trial subscriptions are excluded — no payment has been made yet.
     */
    public function inIntroOffer(): bool
    {
        if (! $this->starts_at || $this->status === 'trial') {
            return false;
        }

        if (($this->plan ?? 'basic') === 'enterprise') {
            return false;
        }

        return now()->isBefore($this->starts_at->copy()->addDays(30));
    }
}

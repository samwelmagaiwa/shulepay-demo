<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class SubscriptionPricingTier extends Model
{
    protected $connection = 'mysql';

    protected $fillable = [
        'plan', 'min_students', 'max_students',
        'price_per_student_cents', 'currency', 'label', 'is_active',
    ];

    protected $casts = [
        'min_students' => 'integer',
        'max_students' => 'integer',
        'price_per_student_cents' => 'integer',
        'is_active' => 'boolean',
    ];

    public function scopeActive(Builder $q): void
    {
        $q->where('is_active', true);
    }

    public function scopeForPlan(Builder $q, string $plan): void
    {
        $q->where('plan', $plan);
    }

    /** Find the single flat-rate price for a plan. */
    public static function resolve(string $plan): ?self
    {
        return static::active()->forPlan($plan)->first();
    }
}

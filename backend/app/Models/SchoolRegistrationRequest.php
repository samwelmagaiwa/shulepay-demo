<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SchoolRegistrationRequest extends Model
{
    protected $connection = 'mysql';

    protected $fillable = [
        'school_name', 'school_level', 'contact_name', 'contact_phone',
        'contact_email', 'contact_role', 'region', 'district', 'address',
        'registration_number', 'approx_students', 'preferred_plan', 'notes',
        'status', 'reviewed_by', 'review_notes', 'reviewed_at', 'school_id',
        'payment_status', 'payment_confirmed_at', 'payment_confirmed_by',
        'payment_method', 'payment_reference', 'payment_amount_cents',
    ];

    protected $casts = [
        'reviewed_at' => 'datetime',
        'payment_confirmed_at' => 'datetime',
        'approx_students' => 'integer',
        'payment_amount_cents' => 'integer',
    ];

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A school's own SMS arrangement, managed by the superadmin.
 *
 * Always lives in the central database, whichever school is currently active.
 * The two keys are encrypted at rest and never serialised.
 */
class SchoolSmsSetting extends Model
{
    /** A school with no row is treated as MODE_DISABLED: SMS stays off until the superadmin turns it on. */
    public const MODE_PLATFORM = 'platform';

    public const MODE_CUSTOM = 'custom';

    public const MODE_DISABLED = 'disabled';

    public const PROVIDERS = ['kilakona', 'beem'];

    protected $connection = 'mysql';

    protected $fillable = [
        'school_id', 'mode', 'provider', 'sender_id', 'api_key', 'secret_key',
        'verified_at', 'last_tested_at', 'last_error', 'updated_by',
    ];

    protected $hidden = ['api_key', 'secret_key'];

    protected function casts(): array
    {
        return [
            'api_key' => 'encrypted',
            'secret_key' => 'encrypted',
            'verified_at' => 'datetime',
            'last_tested_at' => 'datetime',
        ];
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function hasKeys(): bool
    {
        return filled($this->api_key) && filled($this->secret_key);
    }

    /** "••••1234": enough to recognise a key, never enough to use it. */
    public function apiKeyHint(): ?string
    {
        return filled($this->api_key) ? '••••'.substr($this->api_key, -4) : null;
    }
}

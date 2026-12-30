<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Village extends Model
{
    protected $connection = 'mysql'; // central DB — Tanzania locations

    use HasFactory;

    protected $fillable = ['ward_id', 'name'];

    public function ward(): BelongsTo
    {
        return $this->belongsTo(Ward::class, 'ward_id');
    }

    public function places(): HasMany
    {
        return $this->hasMany(Place::class, 'village_id');
    }
}

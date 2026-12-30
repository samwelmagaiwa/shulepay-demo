<?php

namespace App\Traits;

use Illuminate\Database\Eloquent\Builder;

trait BelongsToSchool
{
    protected static function bootBelongsToSchool(): void
    {
        // Auto-scope queries to active school when bound in container.
        // In tenant mode the entire DB belongs to one school — no school_id column exists.
        static::addGlobalScope('school', function (Builder $q) {
            if (app()->bound('tenancy.initialized')) {
                return; // Tenant DB: all rows belong to this school already
            }
            $school = app()->bound('active_school') ? app('active_school') : null;
            if ($school) {
                $q->where($q->getModel()->getTable().'.school_id', $school->id);
            }
        });

        // Auto-set school_id on new records (legacy central-DB mode only)
        static::creating(function ($model) {
            if (app()->bound('tenancy.initialized')) {
                return;
            }
            $school = app()->bound('active_school') ? app('active_school') : null;
            if (empty($model->school_id) && $school) {
                $model->school_id = $school->id;
            }
        });
    }

    /** Remove school scope — used for "Shule Zote" cross-school aggregation. */
    public static function allSchools(): Builder
    {
        return static::withoutGlobalScope('school');
    }
}

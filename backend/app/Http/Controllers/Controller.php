<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

abstract class Controller
{
    /**
     * True when the request is running inside an isolated tenant database.
     * In tenant mode the DB tables have no school_id column — all rows already
     * belong to the school, so manual ->where('school_id', ...) must be skipped.
     */
    protected function isTenantMode(): bool
    {
        return app()->bound('tenancy.initialized');
    }

    /**
     * Returns the school ID to use for manual query filters, or null in tenant
     * mode (where no such column exists and the BelongsToSchool scope is a no-op).
     */
    protected function schoolIdForQuery(Request $request): ?int
    {
        if ($this->isTenantMode()) {
            return null;
        }

        if ($request->filled('school_id')) {
            return $request->integer('school_id');
        }

        if (app()->bound('active_school')) {
            return app('active_school')?->id;
        }

        return auth()->user()?->school_id ?: null;
    }
}

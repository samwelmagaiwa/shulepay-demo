<?php

namespace App\Support;

use App\Models\School;
use App\Models\User;

/**
 * Whether the app is currently running inside one school's isolated tenant
 * database. Tenant tables carry no `school_id` column — every row already
 * belongs to that one school — so any manual `->where('school_id', ...)` or
 * `->create(['school_id' => ...])` against a tenant connection must be skipped,
 * the same way the `BelongsToSchool` trait's global scope already skips itself.
 *
 * This is the single source of truth for that check; controllers, services and
 * console commands should use it instead of each re-testing
 * `app()->bound('tenancy.initialized')` on its own.
 */
final class Tenant
{
    public static function active(): bool
    {
        return app()->bound('tenancy.initialized');
    }

    /** The school currently active, in either mode — or null if none is bound. */
    public static function school(): ?School
    {
        if (app()->bound('tenancy.school')) {
            return app('tenancy.school');
        }

        return app()->bound('active_school') ? app('active_school') : null;
    }

    /** A school id to filter or write by, or null in tenant mode where no such column exists. */
    public static function scopeId(?int $id): ?int
    {
        return self::active() ? null : $id;
    }

    /**
     * An attribute array for `create()`/`update()`, with `school_id` removed when
     * in tenant mode so a mass-assignment never targets a column that isn't there.
     */
    public static function stripSchoolId(array $attributes): array
    {
        if (self::active()) {
            unset($attributes['school_id']);
        }

        return $attributes;
    }

    /**
     * The signed-in user's id, but only if that id actually exists as a row on
     * whichever connection is currently active — otherwise null.
     *
     * Staff of a provisioned school authenticate against that school's own tenant
     * database, so their id is always valid there. A superadmin, though, always
     * authenticates centrally and has no row in any tenant's `users` table — so
     * `auth()->id()` is a real central id that does not exist on the tenant
     * connection. Stamping it into a `*_by` column with a foreign key to `users`
     * (recorded_by, registered_by, generated_by...) then fails with a constraint
     * violation the moment a superadmin acts inside a tenant school. Every such
     * column is nullable, so recording "no one in particular" here is correct —
     * the alternative is the write failing outright.
     */
    public static function actorId(): ?int
    {
        $id = auth()->id();

        if ($id === null || ! self::active()) {
            return $id;
        }

        return User::query()->whereKey($id)->exists() ? $id : null;
    }
}

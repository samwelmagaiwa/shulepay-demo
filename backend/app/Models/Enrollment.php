<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;

class Enrollment extends Model
{
    protected static function booted(): void
    {
        $bust = function (self $enrollment): void {
            $schoolId = app()->bound('tenancy.school')
                ? app('tenancy.school')->id
                : ($enrollment->school_id ?: 'all');
            Cache::forget('dashboard_stats_'.$schoolId.'_'.now()->format('Ymd'));
        };

        static::saved($bust);
        static::deleted($bust);
        // No static::restored($bust) here: Enrollment does not use SoftDeletes, so that
        // event registrar does not exist on it and calling it throws a BadMethodCallException
        // on every single enrollment save or delete, everywhere in the app.
    }

    protected $fillable = [
        'student_id', 'school_id', 'school_class_id', 'academic_year_id',
        'term_id', 'admission_number', 'status', 'admitted_at', 'previous_school',
    ];

    protected $casts = ['admitted_at' => 'date'];

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class);
    }

    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    public function term(): BelongsTo
    {
        return $this->belongsTo(Term::class);
    }
}

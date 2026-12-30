<?php

namespace Tests\Feature\Exam;

use App\Models\GradingScale;
use App\Services\Exam\GradingService;

class GradingScaleTest extends ExamTestCase
{
    private function scale(array $bands): array
    {
        return ['bands' => $bands];
    }

    private function validBands(): array
    {
        return [
            ['grade' => 'A', 'min_marks' => 80, 'points' => 1, 'remark' => 'Excellent'],
            ['grade' => 'B', 'min_marks' => 50, 'points' => 2, 'remark' => 'Good'],
            ['grade' => 'C', 'min_marks' => 0, 'points' => 3, 'remark' => 'Weak'],
        ];
    }

    public function test_a_primary_school_gets_the_psle_scale_by_default(): void
    {
        $this->actingAsRole('teacher_pri')->getJson('/api/grading-scale')
            ->assertOk()
            ->assertJsonPath('data.bands.0.grade', 'A')
            ->assertJsonPath('data.bands.0.min_marks', 81)
            ->assertJsonPath('data.bands.4.grade', 'E');

        $this->assertSame(5, GradingScale::where('school_id', $this->school->id)->count());
    }

    public function test_a_secondary_school_gets_the_csee_scale_by_default(): void
    {
        $this->actingAsRole('teacher_sec', $this->otherSchool)->getJson('/api/grading-scale')
            ->assertOk()
            ->assertJsonPath('data.bands.0.min_marks', 75)
            ->assertJsonPath('data.bands.4.grade', 'F');
    }

    public function test_ranges_are_derived_from_the_band_floors(): void
    {
        $this->actingAsRole('teacher_pri')->getJson('/api/grading-scale')
            ->assertJsonPath('data.ranges.0.from', 81)
            ->assertJsonPath('data.ranges.0.to', 100)
            ->assertJsonPath('data.ranges.1.from', 61)
            ->assertJsonPath('data.ranges.1.to', 80.99);
    }

    public function test_marks_map_to_the_right_grade_on_each_boundary(): void
    {
        $this->actingAsRole('teacher_pri')->getJson('/api/grading-scale');
        $grading = app(GradingService::class);

        foreach ([[100, 'A'], [81, 'A'], [80.99, 'B'], [61, 'B'], [60.99, 'C'], [21, 'D'], [20.99, 'E'], [0, 'E']] as [$marks, $grade]) {
            $this->assertSame($grade, $grading->gradeFor($marks)->grade, "{$marks} should be {$grade}");
        }

        $this->assertNull($grading->gradeFor(null));
    }

    public function test_the_head_teacher_can_replace_the_scale(): void
    {
        $this->actingAsRole('head_teacher')
            ->putJson('/api/grading-scale', $this->scale($this->validBands()))
            ->assertOk()
            ->assertJsonPath('data.bands.0.grade', 'A')
            ->assertJsonCount(3, 'data.bands');

        $this->assertSame(3, GradingScale::where('school_id', $this->school->id)->count());
    }

    public function test_grades_are_stored_upper_case(): void
    {
        $bands = $this->validBands();
        $bands[0]['grade'] = 'a';

        $this->actingAsRole('head_teacher')->putJson('/api/grading-scale', $this->scale($bands))->assertOk();

        $this->assertTrue(GradingScale::where('school_id', $this->school->id)->where('grade', 'A')->exists());
    }

    public function test_a_teacher_cannot_change_the_scale(): void
    {
        $this->actingAsRole('teacher_pri')
            ->putJson('/api/grading-scale', $this->scale($this->validBands()))
            ->assertForbidden();
    }

    public function test_a_scale_must_reach_down_to_zero(): void
    {
        $bands = $this->validBands();
        $bands[2]['min_marks'] = 10;

        $this->actingAsRole('head_teacher')->putJson('/api/grading-scale', $this->scale($bands))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonPath('errors.bands.0', 'The lowest band must start at 0 so every mark has a grade.');
    }

    public function test_duplicate_grades_are_rejected_case_insensitively(): void
    {
        $bands = $this->validBands();
        $bands[1]['grade'] = 'a';

        $this->actingAsRole('head_teacher')->putJson('/api/grading-scale', $this->scale($bands))
            ->assertUnprocessable()
            ->assertJsonPath('errors.bands.0', 'Each grade may appear only once: A is repeated.');
    }

    public function test_two_bands_cannot_start_at_the_same_mark(): void
    {
        $bands = $this->validBands();
        $bands[1]['min_marks'] = 80;

        $this->actingAsRole('head_teacher')->putJson('/api/grading-scale', $this->scale($bands))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('bands');
    }

    public function test_field_errors_name_the_band_that_is_wrong(): void
    {
        $bands = $this->validBands();
        $bands[1]['min_marks'] = 150;
        $bands[2]['grade'] = '';

        // Error keys are literal dotted paths ("bands.1.min_marks"), which
        // assertJsonPath would read as nesting, so use the validation assertion.
        $this->actingAsRole('head_teacher')->putJson('/api/grading-scale', $this->scale($bands))
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'bands.1.min_marks' => 'Band 2: the lowest mark must be between 0 and 100.',
                'bands.2.grade' => 'Band 3: enter the grade (for example A).',
            ]);
    }

    public function test_a_single_band_is_not_a_scale(): void
    {
        $this->actingAsRole('head_teacher')
            ->putJson('/api/grading-scale', $this->scale([['grade' => 'A', 'min_marks' => 0]]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.bands.0', 'A grading scale needs at least two bands.');
    }

    public function test_each_school_keeps_its_own_scale(): void
    {
        $this->actingAsRole('head_teacher')->putJson('/api/grading-scale', $this->scale($this->validBands()))->assertOk();

        $this->actingAsRole('teacher_sec', $this->otherSchool)->getJson('/api/grading-scale')
            ->assertOk()
            ->assertJsonCount(5, 'data.bands')
            ->assertJsonPath('data.bands.0.min_marks', 75);
    }
}

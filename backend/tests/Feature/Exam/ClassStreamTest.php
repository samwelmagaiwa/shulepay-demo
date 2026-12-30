<?php

namespace Tests\Feature\Exam;

class ClassStreamTest extends ExamTestCase
{
    private function create(string $name, ?string $stream = null)
    {
        return $this->postJson('/api/school-classes', ['name' => $name, 'stream' => $stream, 'school_id' => $this->school->id]);
    }

    public function test_a_class_can_have_a_stream(): void
    {
        $this->actingAsRole('academic_pri');

        $this->create('Form 1', 'A')->assertCreated()->assertJsonPath('stream', 'A');
    }

    public function test_streams_of_the_same_class_are_allowed_but_not_repeats(): void
    {
        $this->actingAsRole('academic_pri');

        $this->create('Form 1', 'A')->assertCreated();
        $this->create('Form 1', 'B')->assertCreated();
        $this->create('Form 1', 'a')->assertUnprocessable()->assertJsonValidationErrors('name');
    }

    public function test_a_plain_class_and_a_streamed_class_do_not_clash(): void
    {
        $this->actingAsRole('academic_pri');

        $this->create('Form 2')->assertCreated();
        $this->create('Form 2', 'A')->assertCreated();
        $this->create('Form 2')->assertUnprocessable();
    }

    public function test_renaming_the_stream_is_checked_and_a_class_can_keep_its_own_name(): void
    {
        $this->actingAsRole('academic_pri');
        $a = $this->create('Form 3', 'A')->json('id');
        $b = $this->create('Form 3', 'B')->json('id');

        $this->putJson("/api/school-classes/$b", ['stream' => 'A'])->assertUnprocessable();
        $this->putJson("/api/school-classes/$a", ['stream' => 'A'])->assertOk();
        $this->putJson("/api/school-classes/$b", ['stream' => 'C'])->assertOk()->assertJsonPath('stream', 'C');
    }

    public function test_exam_screens_label_the_class_with_its_stream(): void
    {
        $this->class->update(['stream' => 'A']);

        $this->actingAsRole('academic_pri')->getJson('/api/class-subjects')
            ->assertOk()->assertJsonPath('data.0.label', 'Darasa la 5 A');
    }
}

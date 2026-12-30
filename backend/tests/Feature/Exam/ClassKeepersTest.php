<?php

namespace Tests\Feature\Exam;

use App\Http\Middleware\PlanGate;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Http\Request;

class ClassKeepersTest extends ExamTestCase
{
    public function test_academic_coordinators_and_the_owner_can_create_classes(): void
    {
        foreach (['academic_pri', 'academic_sec', 'admin'] as $i => $role) {
            $this->actingAsRole($role)
                ->postJson('/api/school-classes', ['name' => "Darasa $i", 'school_id' => $this->school->id])
                ->assertCreated();
        }
    }

    public function test_other_staff_cannot_create_classes(): void
    {
        foreach (['teacher_pri', 'accountant', 'parent'] as $role) {
            $this->actingAsRole($role)
                ->postJson('/api/school-classes', ['name' => 'Darasa X', 'school_id' => $this->school->id])
                ->assertForbidden();
        }
    }

    public function test_a_class_name_cannot_repeat_within_a_school(): void
    {
        $this->actingAsRole('academic_pri')
            ->postJson('/api/school-classes', ['name' => strtoupper($this->class->name), 'school_id' => $this->school->id])
            ->assertUnprocessable()->assertJsonValidationErrors('name');
    }

    public function test_another_school_may_reuse_a_class_name(): void
    {
        $this->actingAsRole('academic_pri', $this->otherSchool)
            ->postJson('/api/school-classes', ['name' => $this->class->name, 'school_id' => $this->otherSchool->id])
            ->assertCreated();
    }

    public function test_the_superadmin_can_use_the_exam_module_in_the_school_they_switch_to(): void
    {
        // The frontend school switcher sends this header for a superadmin.
        $this->actingAsRole('superadmin')->withHeader('X-School-Id', (string) $this->school->id);

        $this->getJson('/api/exams/readiness')->assertOk();
        $this->postJson('/api/exams', ['name' => 'Super exam', 'type' => 'test', 'term_id' => $this->term->id])->assertCreated();
        $this->postJson('/api/school-classes', ['name' => 'Darasa la 7'])->assertCreated();
    }

    public function test_the_superadmin_is_not_plan_gated_but_an_owner_on_a_basic_plan_is(): void
    {
        Subscription::create(['school_id' => $this->school->id, 'plan' => 'basic', 'status' => 'active', 'starts_at' => now()->subYear(), 'ends_at' => now()->addMonth()]);

        $run = function (string $role): int {
            $user = User::factory()->create(['school_id' => $this->school->id]);
            $user->assignRole($role);

            $request = Request::create('/api/exams');
            $request->setUserResolver(fn () => $user);
            $request->attributes->set('active_school', $this->school);

            return (new PlanGate)->handle($request, fn () => response('ok'), 'pro')->getStatusCode();
        };

        $this->assertSame(403, $run('admin'));
        $this->assertSame(200, $run('superadmin'));
    }
}

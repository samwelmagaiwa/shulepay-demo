<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

/**
 * The scheduled SMS jobs must stay off until SMS_SCHEDULED_ENABLED is switched on,
 * even though SMS_ENABLED (which the live app uses for absence alerts and receipts)
 * may already be true.
 */
class SchedulerTest extends TestCase
{
    private function scheduled(): array
    {
        return collect(app(Schedule::class)->events())
            ->map(fn ($event) => $event->command ?? $event->description ?? '')
            ->all();
    }

    private function has(array $commands, string $signature): bool
    {
        return collect($commands)->contains(fn ($c) => str_contains($c, $signature));
    }

    public function test_the_sms_jobs_are_not_scheduled_by_default(): void
    {
        $commands = $this->scheduled();

        $this->assertFalse(config('sms.scheduled_enabled'));
        foreach (['promises:send-reminders', 'subscription:reminders', 'reports:weekly'] as $sms) {
            $this->assertFalse($this->has($commands, $sms), "{$sms} must not be scheduled while SMS_SCHEDULED_ENABLED is off");
        }
    }

    public function test_the_jobs_that_send_no_sms_are_scheduled(): void
    {
        $commands = $this->scheduled();

        $this->assertTrue($this->has($commands, 'subscription:transition'));
        $this->assertTrue($this->has($commands, 'transport:document-alerts'));
    }

    public function test_turning_the_switch_on_schedules_the_sms_jobs(): void
    {
        config(['sms.scheduled_enabled' => true]);

        // Re-register the schedule with the switch on.
        require base_path('routes/console.php');

        $commands = $this->scheduled();
        foreach (['promises:send-reminders', 'subscription:reminders', 'reports:weekly'] as $sms) {
            $this->assertTrue($this->has($commands, $sms), "{$sms} should be scheduled once the switch is on");
        }
    }
}

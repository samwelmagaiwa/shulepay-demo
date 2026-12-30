<?php

namespace App\Jobs;

use App\Actions\ProvisionSchool;
use App\Models\School;
use App\Models\Subscription;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

final class ProvisionSchoolJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(
        public readonly School $school,
        public readonly int $trialDays = 14,
    ) {}

    public function handle(ProvisionSchool $action): void
    {
        $result = $action->execute($this->school, $this->trialDays);

        Log::info('Tenant provisioned', [
            'school_id' => $result->school->id,
            'slug' => $result->school->slug,
            'database' => $result->database,
            'url' => $result->tenantUrl(),
            'owner_email' => $result->ownerEmail,
            'owner_created' => $result->ownerCreated,
        ]);
    }

    public function failed(\Throwable $e): void
    {
        Log::error('Tenant provisioning failed', [
            'school_id' => $this->school->id,
            'slug' => $this->school->slug,
            'error' => $e->getMessage(),
        ]);

        // Reset provisioning state so it can be retried
        $this->school->update([
            'is_provisioned' => false,
            'database' => null,
        ]);

        // Remove any partial subscription created before the failure
        Subscription::where('school_id', $this->school->id)->delete();
    }
}

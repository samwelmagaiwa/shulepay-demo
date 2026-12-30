<?php

namespace App\Actions;

use App\Models\School;
use Carbon\Carbon;

final readonly class ProvisionSchoolResult
{
    public function __construct(
        public School $school,
        public string $database,
        public int $trialDays,
        public ?string $ownerEmail = null,
        public ?string $ownerTempPassword = null,
        public bool $ownerCreated = false,
    ) {}

    public function tenantUrl(): string
    {
        $centralDomain = config('tenancy.central_domain', env('CENTRAL_DOMAIN', 'shulepay.nexoryatech.com'));

        return "https://{$this->school->slug}.{$centralDomain}";
    }

    public function trialEndsAt(): Carbon
    {
        return $this->school->subscription?->trial_ends_at
            ?? now()->addDays($this->trialDays);
    }
}

<?php

namespace App\Console\Commands;

use App\Actions\ProvisionSchool;
use App\Models\School;
use Illuminate\Console\Command;

class ProvisionTenant extends Command
{
    protected $signature = 'tenant:provision {slug : School slug} {--trial-days=14 : Trial period in days}';

    protected $description = 'Create a tenant database for a school and run tenant migrations';

    public function handle(ProvisionSchool $action): int
    {
        $slug = $this->argument('slug');
        $school = School::where('slug', $slug)->first();

        if (! $school) {
            $this->error("School with slug '{$slug}' not found.");

            return self::FAILURE;
        }

        if ($school->is_provisioned) {
            $this->warn("School '{$school->name}' is already provisioned (DB: {$school->database}).");

            return self::SUCCESS;
        }

        $this->info("Provisioning tenant for: {$school->name}");

        try {
            $result = $action->execute($school, (int) $this->option('trial-days'));
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->newLine();
        $this->info('✔ Tenant provisioned successfully!');
        $this->table(
            ['Field', 'Value'],
            [
                ['School', $result->school->name],
                ['Slug', $result->school->slug],
                ['Database', $result->database],
                ['URL', $result->tenantUrl()],
                ['Trial ends', $result->trialEndsAt()->toDateString()],
            ]
        );

        return self::SUCCESS;
    }
}

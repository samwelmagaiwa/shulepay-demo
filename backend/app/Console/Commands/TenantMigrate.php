<?php

namespace App\Console\Commands;

use App\Models\School;
use App\Services\TenancyManager;
use Illuminate\Console\Command;

class TenantMigrate extends Command
{
    protected $signature = 'tenant:migrate {slug? : School slug (omit to migrate all)}  {--fresh : Drop all tables and re-migrate} {--seed : Run seeders after migration}';

    protected $description = 'Run tenant migrations for one or all provisioned schools';

    public function __construct(private TenancyManager $tenancy)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $slug = $this->argument('slug');

        $schools = $slug
            ? School::where('slug', $slug)->where('is_provisioned', true)->get()
            : School::where('is_provisioned', true)->get();

        if ($schools->isEmpty()) {
            $this->warn('No provisioned schools found.');

            return self::SUCCESS;
        }

        $failed = 0;

        // One broken school database must not leave the schools after it un-migrated.
        foreach ($schools as $school) {
            $this->newLine();
            $this->info("── Migrating: {$school->name} ({$school->database}) ──");

            if ($this->migrate($school)) {
                $this->info("✔ Done: {$school->name}");
            } else {
                $this->error("Migration failed for {$school->name}.");
                $failed++;
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function migrate(School $school): bool
    {
        $args = [
            '--path' => 'database/migrations/tenant',
            '--force' => true,
        ];

        if ($this->option('seed')) {
            $args['--seed'] = true;
        }

        try {
            $this->tenancy->initialize($school);

            return $this->call($this->option('fresh') ? 'migrate:fresh' : 'migrate', $args) === 0;
        } catch (\Throwable $e) {
            report($e);
            $this->line($e->getMessage());

            return false;
        } finally {
            if ($this->tenancy->isInitialized()) {
                $this->tenancy->end();
            }
        }
    }
}

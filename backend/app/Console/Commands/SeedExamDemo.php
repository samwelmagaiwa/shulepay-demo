<?php

namespace App\Console\Commands;

use App\Models\School;
use App\Services\Exam\ExamDemoSeeder;
use App\Services\TenancyManager;
use Illuminate\Console\Command;

/**
 * Fills one school's exam module with realistic sample data for a presentation: a school year with two
 * terms, classes with pupils and guardians, subjects, teachers with assignments, attendance, and exams in
 * every state (published, being marked, draft) with believable marks, comments and a progress story.
 * Safe to run twice: what already exists is reused.
 */
class SeedExamDemo extends Command
{
    protected $signature = 'exams:seed-demo {school : the school slug}';

    protected $description = 'Add realistic sample classes, pupils, teachers, exams, marks and comments to a school (for demos)';

    public function handle(TenancyManager $tenancy, ExamDemoSeeder $seeder): int
    {
        $school = School::where('slug', $this->argument('school'))->first();
        if (! $school) {
            $this->error('School not found.');

            return self::FAILURE;
        }

        if ($school->is_provisioned) {
            $tenancy->initialize($school);
        } else {
            app()->instance('active_school', $school);
        }

        try {
            $made = $seeder->run($school);
        } finally {
            if ($tenancy->isInitialized()) {
                $tenancy->end();
            }
        }

        foreach ($made as $what => $count) {
            $this->line(sprintf('  %-11s %d', $what, $count));
        }
        $this->info("Exam demo data is ready for {$school->name}.");

        return self::SUCCESS;
    }
}

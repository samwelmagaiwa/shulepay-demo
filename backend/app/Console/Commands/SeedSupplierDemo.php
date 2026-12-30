<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * Fills one school's supplier module with realistic sample data for a presentation:
 * suppliers with every field, bills in every state, payments, goods received, documents.
 * Safe to run twice — a supplier that already exists (by name) is left alone.
 */
class SeedSupplierDemo extends Command
{
    protected $signature = 'suppliers:seed-demo {school : the school slug}';

    protected $description = 'Add realistic sample suppliers, bills, payments and documents to a school (for demos)';

    public function handle(): int
    {
        $demoSchoolSlug = $this->argument('school');

        require base_path('database/demo/supplier_demo.php');

        return self::SUCCESS;
    }
}

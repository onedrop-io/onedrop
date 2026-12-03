<?php

namespace Database\Seeders;

use Database\Seeders\Scenarios\Scenario;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database with known local dev data.
     */
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->command?->warn('Skipping dev seed data outside local/testing.');

            return;
        }

        $dev = app(DevUserSeeder::class)->run();

        // Locally the dev user starts with every scenario, so the app isn't empty (FIXTURE-001). Tests load the ones
        // they need, so their counts and empty states stay their own.
        if (app()->environment('local')) {
            foreach (Scenario::all() as $scenario) {
                $scenario->load($dev);
            }
        }
    }
}

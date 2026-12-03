<?php

namespace App\Console\Commands;

use Database\Seeders\DevUserSeeder;
use Database\Seeders\Scenarios\Scenario;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('scenario:load {names?* : Scenarios to load (all when none are given)} {--list : List the scenarios instead}')]
#[Description('Add named scenarios (projects, chats, tasks, usage) to the dev user, locally. Never removes anything.')]
class LoadScenario extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        if ($this->option('list')) {
            $this->table(['Name', 'Project', 'Shows'], collect(Scenario::all())->map(fn (Scenario $scenario) => [
                $scenario->name(), $scenario->projectName(), $scenario->description(),
            ]));

            return self::SUCCESS;
        }

        // Scenarios are dev data on the dev login (FIXTURE-001); never on a real install.
        if (! app()->environment(['local', 'testing'])) {
            $this->components->error('Scenarios load only in local and testing environments.');

            return self::FAILURE;
        }

        $names = $this->argument('names');
        $scenarios = $names === [] ? Scenario::all() : [];

        foreach ($names as $name) {
            $scenario = Scenario::find($name);

            if ($scenario === null) {
                $this->components->error("No scenario named [{$name}]. Run scenario:load --list to see them.");

                return self::FAILURE;
            }

            $scenarios[] = $scenario;
        }

        $dev = app(DevUserSeeder::class)->run();

        foreach ($scenarios as $scenario) {
            $loaded = $scenario->existing($dev) !== null;
            $project = $scenario->load($dev);

            $this->components->info($loaded
                ? "{$scenario->name()}: already loaded as \"{$project->name}\" (project {$project->id})."
                : "{$scenario->name()}: loaded \"{$project->name}\" (project {$project->id}).");
        }

        return self::SUCCESS;
    }
}

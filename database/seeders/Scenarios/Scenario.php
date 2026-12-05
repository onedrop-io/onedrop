<?php

namespace Database\Seeders\Scenarios;

use App\Models\Project;
use App\Models\Sandbox;
use App\Models\User;

/**
 * A named, realistic state of the app built on the dev user (FIXTURE-001): loaded locally with `scenario:load` to click
 * around in, used by browser tests in place of their own setup, and photographed for the docs (FIXTURE-002).
 *
 * Each scenario is one project, found by its name, so loading it again changes nothing. Times are relative to now and
 * nothing is random, so pictures of it only change when the app does.
 */
abstract class Scenario
{
    /**
     * Every scenario, in the order they're listed.
     *
     * @return list<Scenario>
     */
    public static function all(): array
    {
        return [
            new ChatHistory,
            new TaskBoard,
            new UsageHistory,
            new FailedSandbox,
            new TestedApp,
            new PlantShop,
            new HikingLog,
            new SkillLibrary,
            new BakerySite,
            new HostedApp,
            new PublishedApps,
            new PotluckSignup,
            new Cookbook,
            new ShiftPlanner,
            new DeskBooking,
            new DogGroomer,
            new PickupSoccer,
            new LinkedWorktrees,
        ];
    }

    /**
     * The scenario with the given name, or null.
     */
    public static function find(string $name): ?self
    {
        return collect(self::all())->first(fn (self $scenario) => $scenario->name() === $name);
    }

    /**
     * The short name `scenario:load` takes, e.g. "chat".
     */
    abstract public function name(): string;

    /**
     * One line on what it shows.
     */
    abstract public function description(): string;

    /**
     * The name of the project it builds, which marks it as loaded.
     */
    abstract public function projectName(): string;

    /**
     * Build the scenario's project and everything in it for the dev user.
     */
    abstract protected function build(User $dev): Project;

    /**
     * The scenario's project, built for the dev user unless it already has it.
     */
    public function load(User $dev): Project
    {
        return $this->existing($dev) ?? $this->build($dev);
    }

    /**
     * The dev user's copy of the scenario's project, if it's loaded.
     */
    public function existing(User $dev): ?Project
    {
        return $dev->projects()->where('name', $this->projectName())->first();
    }

    /**
     * A running sandbox for the project, when sandboxes are faked (tests and screenshots). With a real provider the
     * app makes a real one when the project is opened: a made-up one would point at nothing.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function sandbox(Project $project, array $attributes = []): ?Sandbox
    {
        if (config('sandbox.provider') !== 'fake') {
            return null;
        }

        return Sandbox::factory()->for($project)->create(['preview_url' => null, ...$attributes]);
    }
}

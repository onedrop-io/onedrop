<?php

use App\Jobs\BackUpDatabase;
use App\Jobs\SyncMcpRegistry;
use App\Sandbox\DatabaseBackups;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Laravel Cloud has no Docker or host of ours, and wakes a sleeping app for every task: one due every few seconds
// would keep it awake for good.
if (! config('app.laravel_cloud')) {
    // Docker sandboxes don't pause by themselves when idle (SBX-007).
    Schedule::command('sandbox:suspend-idle')->everyFifteenSeconds()->withoutOverlapping();

    // Server monitoring (ADMIN-003): a sample of the server's resources every minute.
    Schedule::command('server:sample')->everyMinute()->withoutOverlapping();

    // Pull request previews for projects the GitHub App's webhook can't reach (GIT-026); hourly below on Cloud.
    Schedule::command('pull-requests:catch-up --unhooked')->everyFiveMinutes()->withoutOverlapping();
}

// Pull requests a webhook missed: GitHub doesn't send a failed one again (GIT-026).
Schedule::command('pull-requests:catch-up')->hourly()->withoutOverlapping();

// Runtime charges for stored images and caps how many an account has; every sandbox image build leaves the
// previous version behind (SBX-003).
Schedule::command('sandbox:prune-images')->hourly()->withoutOverlapping();

// Containers on people's computers whose removal never reached them (the desktop app was closed), and sleep deadlines
// a restarted app forgot (DESK-010).
Schedule::command('sandbox:sweep-computers')->hourly()->withoutOverlapping();

// OneDrop's copy of the MCP Registry, which Settings → MCP servers searches (AGT-021).
Schedule::job(new SyncMcpRegistry)->everySixHours()->name('mcp-registry-sync');

// A snapshot of every project used that day, then old snapshots deleted (SBX-009). After-turn and before-update
// snapshots happen as they come; this catches changes made without the agent (the Shell tab, the app itself).
Schedule::command('sandbox:snapshot')->dailyAt('04:00')->withoutOverlapping();

// Drive's Trash keeps things for 30 days (DRIVE-002).
Schedule::command('drive:purge')->dailyAt('04:30')->withoutOverlapping();

// Database backups (ADMIN-005), on the schedule an admin chose in Settings → Backups.
Schedule::job(new BackUpDatabase)
    ->cron(app(DatabaseBackups::class)->settings()['schedule'])
    ->when(fn (DatabaseBackups $backups) => $backups->scheduled())
    ->name('database-backup');

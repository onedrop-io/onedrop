<?php

use App\Http\Controllers\Api\DesktopActivityController;
use App\Http\Controllers\Api\DesktopDeviceController;
use App\Http\Controllers\Api\DesktopSshKeyController;
use App\Http\Controllers\Api\DesktopTokenController;
use App\Http\Controllers\Api\DesktopTunnelController;
use App\Http\Controllers\Api\DeviceCodeController;
use App\Http\Controllers\Api\SandboxImageController;
use App\Http\Controllers\Api\WorktreeController;
use App\Http\Controllers\Api\WorktreeLinkController;
use App\Http\Middleware\RequireTwoFactor;
use Illuminate\Support\Facades\Route;

// The desktop app's sign-in (DESK-001), and what only it does. With its token, the app also uses the web app's own
// routes (UseDesktopToken).
Route::prefix('v1')->name('api.')->group(function () {
    // The last step of signing in: a one-time code from the browser, and the app's PKCE verifier, for a token.
    Route::post('desktop/token', [DesktopTokenController::class, 'store'])->middleware('throttle:20,1')->name('desktop.token.store');

    // The `sandbox image` workflow, after publishing a new sandbox image (SBX-014): signed by GitHub, not a user.
    Route::post('sandbox-images/published', [SandboxImageController::class, 'published'])->middleware('throttle:20,1')->name('sandbox-images.published');

    // `onedrop login --device` on a machine without a browser (WT-001): a code to enter at /device, then the token.
    Route::post('device/code', [DeviceCodeController::class, 'store'])->middleware('throttle:20,1')->name('device.code.store');
    Route::post('device/token', [DeviceCodeController::class, 'token'])->middleware('throttle:60,1')->name('device.token.store');

    Route::middleware(['auth:sanctum', 'throttle:600,1', RequireTwoFactor::class])->group(function () {
        Route::delete('desktop/token', [DesktopTokenController::class, 'destroy'])->name('desktop.token.destroy');

        // What only the desktop app does (DESK-007..011): its tunnel into a sandbox, its SSH key, this computer as a
        // place to run projects, and what's going on for its menu bar icon.
        Route::post('desktop/projects/{project}/tunnel', [DesktopTunnelController::class, 'store'])->name('desktop.tunnel.store');
        Route::post('desktop/ssh-key', [DesktopSshKeyController::class, 'store'])->name('desktop.ssh-key.store');
        Route::post('desktop/device', [DesktopDeviceController::class, 'store'])->name('desktop.device.store');
        Route::get('desktop/activity', DesktopActivityController::class)->name('desktop.activity');

        // The `onedrop` command and the desktop app's worktrees (WT-001..010; docs/plans/worktrees.md, "Contract").
        Route::get('me', [WorktreeLinkController::class, 'me'])->name('me');
        Route::get('projects/lookup', [WorktreeLinkController::class, 'lookup'])->name('projects.lookup');
        Route::post('projects/link', [WorktreeLinkController::class, 'store'])->middleware('throttle:20,1')->name('projects.link.store');
        Route::patch('projects/{project}/link', [WorktreeLinkController::class, 'update'])->name('projects.link.update');
        Route::delete('projects/{project}/link', [WorktreeLinkController::class, 'destroy'])->name('projects.link.destroy');
        Route::get('projects/{project}/worktrees', [WorktreeController::class, 'index'])->name('projects.worktrees.index');
        Route::put('projects/{project}/worktrees/{key}', [WorktreeController::class, 'update'])->name('projects.worktrees.update');
        Route::delete('projects/{project}/worktrees/{key}', [WorktreeController::class, 'destroy'])->name('projects.worktrees.destroy');
        Route::post('projects/{project}/main/tunnel', [WorktreeController::class, 'mainTunnel'])->name('projects.main.tunnel');
        Route::post('projects/{project}/main/sync', [WorktreeController::class, 'mainSync'])->name('projects.main.sync');
        Route::post('projects/{project}/main/wake', [WorktreeController::class, 'mainWake'])->name('projects.main.wake');
        Route::get('tasks/{task}', [WorktreeController::class, 'show'])->name('tasks.show');
        Route::post('tasks/{task}/wake', [WorktreeController::class, 'wake'])->name('tasks.wake');
        Route::post('tasks/{task}/tunnel', [WorktreeController::class, 'tunnel'])->name('tasks.tunnel');
        Route::post('tasks/{task}/sync', [WorktreeController::class, 'sync'])->name('tasks.sync');
    });
});

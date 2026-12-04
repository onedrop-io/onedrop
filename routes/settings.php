<?php

use App\Http\Controllers\Settings\AgentConnectionController;
use App\Http\Controllers\Settings\DesktopDeviceController;
use App\Http\Controllers\Settings\HomeFolderController;
use App\Http\Controllers\Settings\McpServerController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use App\Http\Controllers\Settings\SocialAccountController;
use App\Http\Controllers\Settings\TwoFactorRequiredController;
use App\Http\Middleware\RequirePasswordIfSet;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function () {
    Route::redirect('settings', '/settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');
});

Route::middleware(['auth', 'verified'])->group(function () {
    // "Secure your account": setting up two-factor sign-in when it's required (AUTH-004).
    Route::get('two-factor/required', [TwoFactorRequiredController::class, 'show'])
        ->middleware(RequirePasswordIfSet::class)
        ->name('two-factor.required');
    Route::post('two-factor/required', [TwoFactorRequiredController::class, 'continue'])->name('two-factor.required.continue');

    Route::delete('settings/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::get('settings/security', [SecurityController::class, 'edit'])
        ->middleware(RequirePasswordIfSet::class)
        ->name('security.edit');

    Route::put('settings/password', [SecurityController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('user-password.update');

    Route::delete('settings/connected-accounts/{socialAccount}', [SocialAccountController::class, 'destroy'])->name('social-accounts.destroy');

    Route::inertia('settings/appearance', 'settings/appearance')->name('appearance.edit');
    Route::inertia('settings/notifications', 'settings/notifications')->name('notifications.edit');

    Route::get('settings/home-folder', [HomeFolderController::class, 'index'])->name('home-folder.index');
    Route::delete('settings/home-folder/{item}', [HomeFolderController::class, 'destroy'])->whereNumber('item')->name('home-folder.destroy');

    // MCP servers the person's agents can use (AGT-021); the callback is where a server's sign-in page sends them back.
    Route::get('settings/mcp-servers', [McpServerController::class, 'index'])->name('mcp-servers.index');
    Route::post('settings/mcp-servers', [McpServerController::class, 'store'])->middleware('throttle:20,1')->name('mcp-servers.store');
    Route::get('settings/mcp-servers/registry', [McpServerController::class, 'registry'])->middleware('throttle:120,1')->name('mcp-servers.registry');
    Route::get('settings/mcp-servers/callback', [McpServerController::class, 'callback'])->name('mcp-servers.callback');
    Route::patch('settings/mcp-servers/{server}', [McpServerController::class, 'update'])->name('mcp-servers.update');
    Route::post('settings/mcp-servers/{server}/sign-in', [McpServerController::class, 'signIn'])->name('mcp-servers.sign-in');
    Route::delete('settings/mcp-servers/{server}', [McpServerController::class, 'destroy'])->name('mcp-servers.destroy');

    Route::get('settings/desktop', [DesktopDeviceController::class, 'index'])->name('desktop-devices.index');
    Route::delete('settings/desktop/{device}', [DesktopDeviceController::class, 'destroy'])->name('desktop-devices.destroy');

    Route::get('settings/ai', [AgentConnectionController::class, 'index'])->name('agent-connections.index');
    Route::post('settings/ai', [AgentConnectionController::class, 'store'])->name('agent-connections.store');
    Route::post('settings/ai/ollama-server', [AgentConnectionController::class, 'ollamaServer'])->middleware('throttle:10,1')->name('agent-connections.ollama-server');
    Route::post('settings/ai/claude-login', [AgentConnectionController::class, 'claudeLogin'])->name('agent-connections.claude-login');
    Route::patch('settings/ai/{connection}', [AgentConnectionController::class, 'update'])->name('agent-connections.update');
    Route::delete('settings/ai/{connection}', [AgentConnectionController::class, 'destroy'])->name('agent-connections.destroy');
});

Route::get('.well-known/passkey-endpoints', function () {
    return response()->json([
        'enroll' => route('security.edit'),
        'manage' => route('security.edit'),
    ]);
})->name('well-known.passkeys');

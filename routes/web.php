<?php

use App\Http\Controllers\AcceptInvitationController;
use App\Http\Controllers\Admin\AbuseReviewController;
use App\Http\Controllers\Admin\BrandingController;
use App\Http\Controllers\Admin\DatabaseBackupController;
use App\Http\Controllers\Admin\HostingProviderController;
use App\Http\Controllers\Admin\OrganizationController as AdminOrganizationController;
use App\Http\Controllers\Admin\SandboxMoveController;
use App\Http\Controllers\Admin\SandboxProviderController;
use App\Http\Controllers\Admin\ServerController;
use App\Http\Controllers\Admin\ServerMonitoringController;
use App\Http\Controllers\AgentModelController;
use App\Http\Controllers\AiCreditsController;
use App\Http\Controllers\AppController;
use App\Http\Controllers\ChatGptAuthController;
use App\Http\Controllers\ClaudeLoginController;
use App\Http\Controllers\ComputerController;
use App\Http\Controllers\DesktopSignInController;
use App\Http\Controllers\DeviceCodeController;
use App\Http\Controllers\DriveController;
use App\Http\Controllers\DriveSyncController;
use App\Http\Controllers\GitHubAppController;
use App\Http\Controllers\GitHubRepositorySearchController;
use App\Http\Controllers\GitHubWebhookController;
use App\Http\Controllers\GroupController;
use App\Http\Controllers\GroupMemberController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\HomeSyncController;
use App\Http\Controllers\ImpersonationController;
use App\Http\Controllers\InstallScriptController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\JoinOrganizationController;
use App\Http\Controllers\OnboardingController;
use App\Http\Controllers\OneDropOAuthController;
use App\Http\Controllers\OpenRouterAuthController;
use App\Http\Controllers\OrganizationController;
use App\Http\Controllers\OrganizationDomainController;
use App\Http\Controllers\OrganizationHostingController;
use App\Http\Controllers\OrganizationMemberController;
use App\Http\Controllers\OrganizationSecretController;
use App\Http\Controllers\ProjectAgentController;
use App\Http\Controllers\ProjectAttachmentController;
use App\Http\Controllers\ProjectAuthController;
use App\Http\Controllers\ProjectBrowserController;
use App\Http\Controllers\ProjectComputerController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\ProjectDatabaseController;
use App\Http\Controllers\ProjectDemoController;
use App\Http\Controllers\ProjectDeveloperController;
use App\Http\Controllers\ProjectDomainController;
use App\Http\Controllers\ProjectFileController;
use App\Http\Controllers\ProjectFlagController;
use App\Http\Controllers\ProjectGitController;
use App\Http\Controllers\ProjectGrowthController;
use App\Http\Controllers\ProjectHomeFolderController;
use App\Http\Controllers\ProjectHostingController;
use App\Http\Controllers\ProjectIconController;
use App\Http\Controllers\ProjectLogController;
use App\Http\Controllers\ProjectMessageController;
use App\Http\Controllers\ProjectMonitoringController;
use App\Http\Controllers\ProjectOrderController;
use App\Http\Controllers\ProjectPublicationController;
use App\Http\Controllers\ProjectPullRequestController;
use App\Http\Controllers\ProjectRequirementsController;
use App\Http\Controllers\ProjectSearchController;
use App\Http\Controllers\ProjectSecretController;
use App\Http\Controllers\ProjectServiceController;
use App\Http\Controllers\ProjectShareController;
use App\Http\Controllers\ProjectSkillController;
use App\Http\Controllers\ProjectStorageController;
use App\Http\Controllers\ProjectTestController;
use App\Http\Controllers\PullRequestReviewController;
use App\Http\Controllers\RecipeController;
use App\Http\Controllers\SandboxActivityController;
use App\Http\Controllers\SandboxAiController;
use App\Http\Controllers\SandboxEventController;
use App\Http\Controllers\SandboxGatewayController;
use App\Http\Controllers\SandboxGitController;
use App\Http\Controllers\SandboxKeepAwakeController;
use App\Http\Controllers\SandboxMcpController;
use App\Http\Controllers\SandboxRetryController;
use App\Http\Controllers\SandboxWorkController;
use App\Http\Controllers\ShareController;
use App\Http\Controllers\ShellController;
use App\Http\Controllers\SkillController;
use App\Http\Controllers\SocialLoginController;
use App\Http\Controllers\SshKeyController;
use App\Http\Controllers\StartController;
use App\Http\Controllers\TaskAgentController;
use App\Http\Controllers\TaskController;
use App\Http\Controllers\TaskMessageController;
use App\Http\Controllers\TemplateScreenshotController;
use App\Http\Controllers\UsageController;
use App\Http\Controllers\UserController;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RefuseLinkedChanges;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

Route::get('/', HomeController::class)->name('home');
// Installing the `onedrop` command from a terminal (WT-001).
Route::get('{script}', InstallScriptController::class)->where('script', 'cli|cli\.ps1')->middleware('throttle:60,1')->name('install-script');
// Starting a project from the home page (HOME-004), and the free apps' pictures shown there and on the new-project page.
Route::post('start', [StartController::class, 'store'])->middleware('throttle:30,1')->name('start');
Route::delete('start', [StartController::class, 'destroy'])->name('start.destroy');
Route::get('templates/screenshots', TemplateScreenshotController::class)->middleware('throttle:60,1')->name('templates.screenshots');
Route::inertia('pricing', 'pricing')->name('pricing');
Route::get('recipes', [RecipeController::class, 'index'])->name('recipes.index');
Route::get('recipes/{recipe}/{language?}', [RecipeController::class, 'show'])->where('language', '[a-z]{2}')->name('recipes.show');

// The home page's animation on its own (HOME-006), so it outlives any home page redesign. Never delete it.
Route::inertia('universe', 'universe')->name('universe');

// The short install URL (INSTALL-001): `curl -fsSL https://onedrop.io/install | sh` follows this to the script on main.
Route::redirect('install', 'https://raw.githubusercontent.com/onedrop-io/onedrop/main/install.sh')->name('install');

// Shared projects' public pages (SHARE-001) and "Remix this" (SHARE-002).
Route::get('s/{share}', [ShareController::class, 'show'])->name('shares.show');
Route::get('s/{share}/card.png', [ShareController::class, 'card'])->name('shares.card');
Route::get('s/{share}/screenshot.png', [ShareController::class, 'screenshot'])->name('shares.screenshot');
Route::post('s/{share}/remix', [ShareController::class, 'remix'])->middleware('throttle:30,1')->name('shares.remix');

Route::get('invite/{token}', AcceptInvitationController::class)->name('invitations.accept');

// The install's own logo (ADMIN-001); the sign-in page shows it too.
Route::get('branding/logo', [BrandingController::class, 'logo'])->name('branding.logo');

// Log in with Google, GitHub, etc. Signed-in users use the same routes to connect a provider.
Route::middleware('throttle:20,1')->group(function () {
    // A provider account connected to several logins asks which one to continue as (AUTH-003).
    Route::middleware('guest')->group(function () {
        Route::get('login/choose', [SocialLoginController::class, 'choose'])->name('social.choose');
        Route::post('login/choose', [SocialLoginController::class, 'chosen'])->name('social.chosen');
    });
    Route::get('login/{provider}', [SocialLoginController::class, 'redirect'])->name('social.redirect');
    Route::get('login/{provider}/callback', [SocialLoginController::class, 'callback'])->name('social.callback');
});

// Preview/shell addresses on servers. No session here: the app's login cookie never reaches these hosts.
Route::withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class, HandleInertiaRequests::class])->group(function () {
    // Apple posts its sign-in back from its own site, which carries no session cookie; starting one here would replace
    // the person's real session, so this only passes it on to the callback as a normal visit (AUTH-003).
    Route::post('login/apple/callback', [SocialLoginController::class, 'relay'])->middleware('throttle:20,1')->name('social.apple-relay');

    // Used by Caddy to authorize preview/shell traffic and on-demand certificates.
    Route::get('sandbox-gateway/authorize', [SandboxGatewayController::class, 'authorize'])->name('sandbox-gateway.authorize');
    Route::get('sandbox-gateway/certificate', [SandboxGatewayController::class, 'certificate'])->name('sandbox-gateway.certificate');

    // Served on each preview/shell address: trades the app's hand-off token for that address's cookie.
    Route::get('__onedrop/enter', [SandboxGatewayController::class, 'enter'])->name('sandbox-gateway.enter');
});

// "Sign in with OneDrop" for apps built here: called by each app's server, authenticated by its client secret or access token.
Route::withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class, HandleInertiaRequests::class])
    ->middleware('throttle:60,1')
    ->group(function () {
        Route::post('oauth/token', [OneDropOAuthController::class, 'token'])->name('onedrop.token');
        Route::get('oauth/userinfo', [OneDropOAuthController::class, 'userinfo'])->name('onedrop.userinfo');
    });

// The GitHub App's webhook: pull requests for their previews (GIT-026), signed with GITHUB_WEBHOOK_SECRET.
Route::withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class, HandleInertiaRequests::class])
    ->middleware('throttle:600,1')
    ->post('github/webhook', [GitHubWebhookController::class, 'store'])
    ->name('github.webhook');

// Called by the agent forwarder inside a sandbox; authenticated by a per-run bearer token. Tasks' runs
// report to their own address (TASK-001), and a sandbox may run several at once.
Route::post('sandbox-events/{sandbox}', [SandboxEventController::class, 'store'])
    ->middleware('throttle:3000,1')
    ->name('sandbox-events.store');
Route::post('sandbox-events/{sandbox}/tasks/{task}', [SandboxEventController::class, 'store'])
    ->middleware('throttle:3000,1')
    ->name('sandbox-events.tasks.store');
// Called by the file watcher inside a sandbox (FILE-004); the sandbox gets this signed address when it's created.
Route::post('sandbox-events/{sandbox}/files', [SandboxEventController::class, 'filesChanged'])
    ->middleware(['signed:relative', 'throttle:600,1'])
    ->name('sandbox-events.files');

// Called by background work in a sandbox once it's over (a snapshot, a move's files, a git fetch), so the app carries on
// without checking back; each gets its signed address when it starts.
Route::middleware(['signed:relative', 'throttle:600,1'])->group(function () {
    Route::post('sandbox-events/snapshots/{snapshot}/done', [SandboxWorkController::class, 'snapshot'])->name('sandbox-events.snapshots.done');
    Route::post('sandbox-events/moves/{move}/done', [SandboxWorkController::class, 'move'])->name('sandbox-events.moves.done');
    Route::post('sandbox-events/projects/{project}/fetched', [SandboxWorkController::class, 'fetched'])->name('sandbox-events.fetched');
});

// Called by a hosting deploy's builder machine with its log (HOST-001); it gets this signed address when it starts.
Route::post('sandbox-events/deployments/{deployment}/log', [ProjectHostingController::class, 'log'])
    ->middleware(['signed', 'throttle:60,1'])
    ->name('hosting.deployments.log');

// Called by the Drive daemon inside a sandbox (DRIVE-003, DRIVE-004); authenticated by the sandbox's own token.
Route::withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class, HandleInertiaRequests::class])
    ->middleware('throttle:1200,1')
    ->prefix('drive-sync/{sandbox}')
    ->group(function () {
        Route::get('/', [DriveSyncController::class, 'state'])->name('drive-sync.state');
        Route::post('folders', [DriveSyncController::class, 'folder'])->name('drive-sync.folders');
        Route::post('uploads', [DriveSyncController::class, 'startUpload'])->name('drive-sync.uploads');
        Route::put('uploads/parts/{part}', [DriveSyncController::class, 'uploadPart'])->whereNumber('part')->name('drive-sync.uploads.part');
        Route::post('files', [DriveSyncController::class, 'file'])->name('drive-sync.files');
        Route::patch('items/{item}', [DriveSyncController::class, 'update'])->whereNumber('item')->name('drive-sync.items.update');
        Route::delete('items/{item}', [DriveSyncController::class, 'destroy'])->whereNumber('item')->name('drive-sync.items.destroy');
        Route::get('items/{item}/content', [DriveSyncController::class, 'content'])->whereNumber('item')->name('drive-sync.items.content');
    });

// The same API for the second Drive daemon, which keeps the sandbox's home folder in step with its owner's Home
// (DRIVE-005); its own rate limit, since a first sync sends a whole home folder.
Route::withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class, HandleInertiaRequests::class])
    ->middleware('throttle:1200,1,home-sync')
    ->prefix('home-sync/{sandbox}')
    ->group(function () {
        Route::get('/', [HomeSyncController::class, 'state'])->name('home-sync.state');
        Route::post('folders', [HomeSyncController::class, 'folder'])->name('home-sync.folders');
        Route::post('uploads', [HomeSyncController::class, 'startUpload'])->name('home-sync.uploads');
        Route::put('uploads/parts/{part}', [HomeSyncController::class, 'uploadPart'])->whereNumber('part')->name('home-sync.uploads.part');
        Route::post('files', [HomeSyncController::class, 'file'])->name('home-sync.files');
        Route::patch('items/{item}', [HomeSyncController::class, 'update'])->whereNumber('item')->name('home-sync.items.update');
        Route::delete('items/{item}', [HomeSyncController::class, 'destroy'])->whereNumber('item')->name('home-sync.items.destroy');
        Route::get('items/{item}/content', [HomeSyncController::class, 'content'])->whereNumber('item')->name('home-sync.items.content');
    });

// Called by `ask` in a sandbox's shell (SBX-012); the sandbox gets this signed address when it's created.
Route::get('sandbox-ai/{sandbox}', [SandboxAiController::class, 'show'])
    ->middleware(['signed:relative', 'throttle:30,1'])
    ->name('sandbox-ai.show');

// Called by an agent in a sandbox, with its run's events token, to reach one of the project owner's MCP servers (AGT-021).
Route::withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class, HandleInertiaRequests::class])
    ->match(['GET', 'POST', 'DELETE'], 'sandbox-mcp/{sandbox}/{server}', SandboxMcpController::class)
    ->middleware('throttle:1200,1')
    ->name('sandbox-mcp.proxy');

// Called by git's credential helper in a sandbox (GIT-021); GitOrigin gives the sandbox this signed address.
Route::get('sandbox-git/{sandbox}/token', [SandboxGitController::class, 'token'])
    ->middleware(['signed:relative', 'throttle:60,1'])
    ->name('sandbox-git.token');

// Back to the admin's own account (USR-003). Only `auth`: the person being impersonated may not have verified their email.
Route::delete('impersonation', [ImpersonationController::class, 'destroy'])->middleware('auth')->name('impersonation.destroy');

Route::middleware(['auth', 'verified', 'organization'])->group(function () {
    Route::get('oauth/authorize', [OneDropOAuthController::class, 'authorize'])->middleware('throttle:60,1')->name('onedrop.authorize');
    // Signing in to the desktop app (DESK-001): the app opens this page, and gets the browser back with a one-time code.
    Route::get('desktop/authorize', [DesktopSignInController::class, 'show'])->middleware('throttle:60,1')->name('desktop.authorize');
    Route::post('desktop/authorize', [DesktopSignInController::class, 'store'])->middleware('throttle:20,1')->name('desktop.authorize.store');
    // Signing in `onedrop login --device` (WT-001): enter the code it shows, and allow that computer in.
    Route::get('device', [DeviceCodeController::class, 'show'])->middleware('throttle:60,1')->name('device.show');
    Route::post('device', [DeviceCodeController::class, 'store'])->middleware('throttle:20,1')->name('device.store');
    Route::get('onboarding/ai', [OnboardingController::class, 'ai'])->name('onboarding.ai');
    Route::post('onboarding/ai/skip', [OnboardingController::class, 'skipAi'])->name('onboarding.ai.skip');
    // Connect GitHub after sign-up, or skip it (GIT-032).
    Route::get('onboarding/github', [OnboardingController::class, 'github'])->name('onboarding.github');
    Route::post('onboarding/github/skip', [OnboardingController::class, 'skipGitHub'])->name('onboarding.github.skip');
    Route::get('onboarding/repository', [OnboardingController::class, 'repository'])->name('onboarding.repository');
    // Local only: through the steps after sign-up again.
    Route::get('onboarding/restart', [OnboardingController::class, 'restart'])->name('onboarding.restart');
    Route::get('auth/openrouter', [OpenRouterAuthController::class, 'redirect'])->name('openrouter.redirect');
    Route::get('auth/openrouter/callback', [OpenRouterAuthController::class, 'callback'])->name('openrouter.callback');
    Route::post('auth/chatgpt', [ChatGptAuthController::class, 'store'])->middleware('throttle:10,1')->name('chatgpt.store');
    Route::post('auth/chatgpt/poll', [ChatGptAuthController::class, 'poll'])->middleware('throttle:60,1')->name('chatgpt.poll');

    // A project's icon, also for the Apps page (APPS-002), which opens without an AI connection.
    Route::get('projects/{project}/icon', [ProjectIconController::class, 'show'])->name('projects.icon.show');

    // Previews and shells (the project's people), and privately published apps (anyone signed in, AI set up or not).
    Route::get('projects/{project}/open/{kind}', [SandboxGatewayController::class, 'open'])->name('projects.gateway.open');
    // The desktop app opening a preview or shell in a window of its own (DESK-002): a fresh hand-off for it.
    Route::get('desktop/gateway', [SandboxGatewayController::class, 'desktop'])->name('desktop.gateway');

    Route::middleware('agent.connected')->group(function () {
        // Where signing in lands: the new-project page of the organization the user used last (ORG-002).
        Route::get('dashboard', [OrganizationController::class, 'current'])->name('dashboard');

        Route::prefix('o/{organization}')->group(function () {
            Route::get('/', [ProjectController::class, 'create'])->name('organizations.home');
            Route::post('projects', [ProjectController::class, 'store'])->name('projects.store');
            Route::get('projects/search', ProjectSearchController::class)->name('projects.search');
            Route::get('ai-credits', AiCreditsController::class)->name('organizations.ai-credits');
            Route::put('projects/sort', [ProjectOrderController::class, 'sort'])->name('projects.sort');
            Route::put('projects/order', [ProjectOrderController::class, 'update'])->name('projects.order');
        });

        Route::get('projects/{project}', [ProjectController::class, 'show'])->name('projects.show');
        Route::patch('projects/{project}', [ProjectController::class, 'update'])->name('projects.update');
        Route::delete('projects/{project}', [ProjectController::class, 'destroy'])->name('projects.destroy');
        Route::post('projects/{project}/name', [ProjectController::class, 'regenerateName'])->name('projects.name.regenerate');
        Route::post('projects/{project}/messages', [ProjectMessageController::class, 'store'])->middleware(RefuseLinkedChanges::class.':local')->name('projects.messages.store');
        Route::get('projects/{project}/messages/{message}/detail', [ProjectMessageController::class, 'detail'])->name('projects.messages.detail');
        Route::get('projects/{project}/attachments/{attachment}', [ProjectAttachmentController::class, 'show'])->name('projects.attachments.show');
        Route::post('projects/{project}/sandbox/activity', [SandboxActivityController::class, 'store'])->name('projects.sandbox.activity');
        Route::post('projects/{project}/sandbox/keep-awake', [SandboxKeepAwakeController::class, 'store'])->name('projects.sandbox.keep-awake');
        Route::delete('projects/{project}/sandbox/keep-awake', [SandboxKeepAwakeController::class, 'destroy'])->name('projects.sandbox.keep-awake.destroy');
        Route::get('projects/{project}/files', [ProjectFileController::class, 'index'])->name('projects.files.index');
        Route::get('projects/{project}/files/version', [ProjectFileController::class, 'version'])->name('projects.files.version');
        Route::get('projects/{project}/files/search', [ProjectFileController::class, 'search'])->name('projects.files.search');
        Route::get('projects/{project}/files/show', [ProjectFileController::class, 'show'])->name('projects.files.show');
        Route::put('projects/{project}/files', [ProjectFileController::class, 'update'])->middleware(RefuseLinkedChanges::class.':main')->name('projects.files.update');
        Route::post('projects/{project}/files', [ProjectFileController::class, 'store'])->middleware(RefuseLinkedChanges::class.':main')->name('projects.files.store');
        Route::post('projects/{project}/files/upload', [ProjectFileController::class, 'upload'])->middleware(RefuseLinkedChanges::class.':main')->name('projects.files.upload');
        Route::post('projects/{project}/files/move', [ProjectFileController::class, 'move'])->middleware(RefuseLinkedChanges::class.':main')->name('projects.files.move');
        Route::delete('projects/{project}/files', [ProjectFileController::class, 'destroy'])->middleware(RefuseLinkedChanges::class.':main')->name('projects.files.destroy');
        Route::get('projects/{project}/files/download', [ProjectFileController::class, 'download'])->name('projects.files.download');
        Route::get('projects/{project}/logs', [ProjectLogController::class, 'index'])->name('projects.logs.index');
        Route::get('projects/{project}/services', [ProjectServiceController::class, 'index'])->name('projects.services.index');
        Route::post('projects/{project}/services/preview/restart', [ProjectServiceController::class, 'restartPreview'])->name('projects.services.preview.restart');
        Route::get('projects/{project}/services/logs', [ProjectServiceController::class, 'allLogs'])->name('projects.services.all-logs');
        Route::get('projects/{project}/services/{name}/logs', [ProjectServiceController::class, 'logs'])->name('projects.services.logs');
        Route::put('projects/{project}/services/{name}', [ProjectServiceController::class, 'update'])->name('projects.services.update');
        Route::post('projects/{project}/sandbox/retry', [SandboxRetryController::class, 'store'])->name('projects.sandbox.retry');
        Route::get('projects/{project}/home-folder', [ProjectHomeFolderController::class, 'show'])->name('projects.home-folder.show');
        Route::patch('projects/{project}/home-folder', [ProjectHomeFolderController::class, 'update'])->name('projects.home-folder.update');
        Route::get('projects/{project}/requirements', [ProjectRequirementsController::class, 'show'])->name('projects.requirements.show');
        Route::patch('projects/{project}/requirements', [ProjectRequirementsController::class, 'update'])->name('projects.requirements.update');
        Route::get('projects/{project}/tests', [ProjectTestController::class, 'index'])->name('projects.tests.index');
        Route::post('projects/{project}/tests/run', [ProjectTestController::class, 'store'])->name('projects.tests.run');
        Route::post('projects/{project}/tests/write', [ProjectTestController::class, 'write'])->name('projects.tests.write');
        Route::post('projects/{project}/tests/runner', [ProjectTestController::class, 'openRunner'])->name('projects.tests.runner.open');
        Route::delete('projects/{project}/tests/runner', [ProjectTestController::class, 'closeRunner'])->name('projects.tests.runner.close');
        Route::get('projects/{project}/browser', [ProjectBrowserController::class, 'show'])->name('projects.browser.show');
        Route::post('projects/{project}/browser', [ProjectBrowserController::class, 'store'])->name('projects.browser.store');
        Route::delete('projects/{project}/browser', [ProjectBrowserController::class, 'destroy'])->name('projects.browser.destroy');
        Route::get('projects/{project}/tests/recording', [ProjectTestController::class, 'recording'])->name('projects.tests.recording');
        Route::get('projects/{project}/demo', [ProjectDemoController::class, 'show'])->name('projects.demo.show');
        Route::put('projects/{project}/demo', [ProjectDemoController::class, 'update'])->name('projects.demo.update');
        Route::post('projects/{project}/demo/render', [ProjectDemoController::class, 'render'])->name('projects.demo.render');
        Route::post('projects/{project}/demo/write', [ProjectDemoController::class, 'write'])->name('projects.demo.write');
        Route::get('projects/{project}/demo/video', [ProjectDemoController::class, 'video'])->name('projects.demo.video');
        Route::get('projects/{project}/monitoring', [ProjectMonitoringController::class, 'show'])->name('projects.monitoring.show');
        Route::get('projects/{project}/database/connections', [ProjectDatabaseController::class, 'connections'])->name('projects.database.connections');
        Route::get('projects/{project}/database/tables', [ProjectDatabaseController::class, 'tables'])->name('projects.database.tables');
        Route::get('projects/{project}/database/rows', [ProjectDatabaseController::class, 'rows'])->name('projects.database.rows');
        Route::post('projects/{project}/database/changes', [ProjectDatabaseController::class, 'change'])->name('projects.database.change');
        Route::post('projects/{project}/database/query', [ProjectDatabaseController::class, 'query'])->name('projects.database.query');
        Route::post('projects/{project}/database/write-query', [ProjectDatabaseController::class, 'writeQuery'])->name('projects.database.write-query');
        Route::post('projects/{project}/database/download', [ProjectDatabaseController::class, 'download'])->name('projects.database.download');
        Route::get('projects/{project}/auth', [ProjectAuthController::class, 'show'])->name('projects.auth.show');
        Route::get('projects/{project}/auth/users', [ProjectAuthController::class, 'users'])->name('projects.auth.users');
        Route::get('projects/{project}/auth/users/export', [ProjectAuthController::class, 'export'])->name('projects.auth.users.export');
        Route::post('projects/{project}/auth/users/{user}/sign-in', [ProjectAuthController::class, 'signInAs'])->name('projects.auth.users.sign-in');
        Route::put('projects/{project}/auth/onedrop', [ProjectAuthController::class, 'oneDropAccess'])->name('projects.auth.onedrop');
        Route::post('projects/{project}/auth/users', [ProjectAuthController::class, 'storeUser'])->name('projects.auth.users.store');
        Route::patch('projects/{project}/auth/users/{user}', [ProjectAuthController::class, 'updateUser'])->name('projects.auth.users.update');
        Route::delete('projects/{project}/auth/users/{user}', [ProjectAuthController::class, 'destroyUser'])->name('projects.auth.users.destroy');
        Route::post('projects/{project}/auth/users/{user}/sign-out', [ProjectAuthController::class, 'signOutUser'])->name('projects.auth.users.sign-out');
        Route::post('projects/{project}/auth/helper', [ProjectAuthController::class, 'helper'])->name('projects.auth.helper');
        Route::put('projects/{project}/auth/keys', [ProjectAuthController::class, 'keys'])->name('projects.auth.keys');
        Route::post('projects/{project}/auth/setup', [ProjectAuthController::class, 'setup'])->name('projects.auth.setup');
        Route::get('projects/{project}/growth', [ProjectGrowthController::class, 'show'])->name('projects.growth.show');
        Route::post('projects/{project}/growth/seo-scan', [ProjectGrowthController::class, 'scan'])->name('projects.growth.scan');
        Route::post('projects/{project}/growth/events', [ProjectGrowthController::class, 'addEvents'])->name('projects.growth.events');
        Route::post('projects/{project}/share', [ProjectShareController::class, 'store'])->middleware(RefuseLinkedChanges::class.':local')->name('projects.share.store');
        Route::post('projects/{project}/share/card', [ProjectShareController::class, 'refresh'])->name('projects.share.refresh');
        Route::delete('projects/{project}/share', [ProjectShareController::class, 'destroy'])->name('projects.share.destroy');
        Route::post('projects/{project}/icon', [ProjectIconController::class, 'update'])->name('projects.icon.update');
        Route::post('projects/{project}/icon/draw', [ProjectIconController::class, 'draw'])->name('projects.icon.draw');
        Route::get('projects/{project}/domains', [ProjectDomainController::class, 'index'])->name('projects.domains.index');
        Route::post('projects/{project}/domains', [ProjectDomainController::class, 'store'])->middleware(RefuseLinkedChanges::class.':local')->name('projects.domains.store');
        Route::scopeBindings()->group(function () {
            Route::patch('projects/{project}/domains/{domain}', [ProjectDomainController::class, 'update'])->name('projects.domains.update');
            Route::post('projects/{project}/domains/{domain}/check', [ProjectDomainController::class, 'check'])->name('projects.domains.check');
            Route::delete('projects/{project}/domains/{domain}', [ProjectDomainController::class, 'destroy'])->name('projects.domains.destroy');
        });
        Route::get('projects/{project}/flags', [ProjectFlagController::class, 'index'])->name('projects.flags.index');
        Route::post('projects/{project}/flags', [ProjectFlagController::class, 'store'])->name('projects.flags.store');
        Route::patch('projects/{project}/flags/{flag}', [ProjectFlagController::class, 'update'])->name('projects.flags.update');
        Route::delete('projects/{project}/flags/{flag}', [ProjectFlagController::class, 'destroy'])->name('projects.flags.destroy');
        Route::get('projects/{project}/skills', [ProjectSkillController::class, 'index'])->name('projects.skills.index');
        Route::post('projects/{project}/skills', [ProjectSkillController::class, 'store'])->name('projects.skills.store');
        Route::post('projects/{project}/skills/import', [ProjectSkillController::class, 'import'])->name('projects.skills.import');
        Route::get('projects/{project}/skills/browse', [ProjectSkillController::class, 'browse'])->middleware('throttle:120,1')->name('projects.skills.browse');
        Route::get('projects/{project}/skills/browse/show', [ProjectSkillController::class, 'browseShow'])->name('projects.skills.browse.show');
        Route::post('projects/{project}/skills/browse', [ProjectSkillController::class, 'browseAdd'])->name('projects.skills.browse.add');
        Route::post('projects/{project}/skills/upload', [ProjectSkillController::class, 'upload'])->name('projects.skills.upload');
        Route::post('projects/{project}/skills/agent', [ProjectSkillController::class, 'create'])->name('projects.skills.create');
        Route::put('projects/{project}/skills/{skill}/enabled', [ProjectSkillController::class, 'toggle'])->name('projects.skills.toggle');
        Route::get('projects/{project}/project-skills', [ProjectSkillController::class, 'projectIndex'])->name('projects.project-skills.index');
        Route::get('projects/{project}/project-skills/show', [ProjectSkillController::class, 'projectShow'])->name('projects.project-skills.show');
        Route::post('projects/{project}/project-skills/save', [ProjectSkillController::class, 'saveProject'])->name('projects.project-skills.save');
        Route::get('skills/{skill}', [SkillController::class, 'show'])->name('skills.show');
        Route::patch('skills/{skill}', [SkillController::class, 'update'])->name('skills.update');
        Route::delete('skills/{skill}', [SkillController::class, 'destroy'])->name('skills.destroy');
        Route::get('projects/{project}/git/github-app/install', [GitHubAppController::class, 'install'])->name('projects.git.github-app.install');
        Route::get('projects/{project}/git/github-app/repositories', [GitHubAppController::class, 'repositories'])->name('projects.git.github-app.repositories');
        Route::get('projects/{project}/git/github-app/branches', [GitHubAppController::class, 'branches'])->name('projects.git.github-app.branches');
        Route::get('projects/{project}/git/github-app/availability', [GitHubAppController::class, 'availability'])->name('projects.git.github-app.availability');
        Route::post('projects/{project}/git/github-app/repositories', [GitHubAppController::class, 'create'])->name('projects.git.github-app.create');
        Route::put('projects/{project}/git/github-app/remote', [GitHubAppController::class, 'connect'])->name('projects.git.github-app.connect');
        Route::get('github/install', [GitHubAppController::class, 'installForImport'])->name('github-app.install');
        Route::get('github/repositories', [GitHubAppController::class, 'importable'])->name('github-app.repositories');
        Route::get('github/search', GitHubRepositorySearchController::class)->middleware('throttle:60,1')->name('github.search');
        Route::get('github/callback', [GitHubAppController::class, 'callback'])->name('github-app.callback');
        Route::get('projects/{project}/git', [ProjectGitController::class, 'index'])->name('projects.git.index');
        Route::get('projects/{project}/git/commits', [ProjectGitController::class, 'log'])->name('projects.git.log');
        Route::get('projects/{project}/git/commits/{sha}', [ProjectGitController::class, 'show'])->where('sha', '[0-9a-f]{7,40}')->name('projects.git.show');
        Route::get('projects/{project}/git/commits/{sha}/diff', [ProjectGitController::class, 'diff'])->where('sha', '[0-9a-f]{7,40}')->name('projects.git.diff');
        Route::get('projects/{project}/git/changes/diff', [ProjectGitController::class, 'changeDiff'])->name('projects.git.change-diff');
        Route::get('projects/{project}/git/task-changes', [ProjectGitController::class, 'taskChanges'])->name('projects.git.task-changes');
        Route::post('projects/{project}/git/commit', [ProjectGitController::class, 'commit'])->name('projects.git.commit');
        Route::post('projects/{project}/git/commit/draft', [ProjectGitController::class, 'draftMessage'])->name('projects.git.draft-message');
        Route::post('projects/{project}/git/stage', [ProjectGitController::class, 'stage'])->name('projects.git.stage');
        Route::post('projects/{project}/git/unstage', [ProjectGitController::class, 'unstage'])->name('projects.git.unstage');
        Route::post('projects/{project}/git/stage-lines', [ProjectGitController::class, 'stageLines'])->name('projects.git.stage-lines');
        Route::get('projects/{project}/git/checkpoints', [ProjectGitController::class, 'checkpoints'])->name('projects.git.checkpoints');
        Route::post('projects/{project}/git/checkpoints/restore', [ProjectGitController::class, 'restoreCheckpoint'])->name('projects.git.restore-checkpoint');
        Route::patch('projects/{project}/git/settings', [ProjectGitController::class, 'settings'])->name('projects.git.settings');
        Route::post('projects/{project}/git/discard', [ProjectGitController::class, 'discard'])->name('projects.git.discard');
        Route::post('projects/{project}/git/discard-hunk', [ProjectGitController::class, 'discardHunk'])->name('projects.git.discard-hunk');
        Route::post('projects/{project}/git/switch', [ProjectGitController::class, 'switch'])->name('projects.git.switch');
        Route::post('projects/{project}/git/restore', [ProjectGitController::class, 'restore'])->name('projects.git.restore');
        Route::put('projects/{project}/git/remote', [ProjectGitController::class, 'connect'])->name('projects.git.connect');
        Route::delete('projects/{project}/git/remote', [ProjectGitController::class, 'disconnect'])->name('projects.git.disconnect');
        Route::post('projects/{project}/git/remote/github', [ProjectGitController::class, 'github'])->name('projects.git.github');
        Route::post('projects/{project}/git/undo-commit', [ProjectGitController::class, 'undoCommit'])->name('projects.git.undo-commit');
        Route::post('projects/{project}/git/combine/draft', [ProjectGitController::class, 'combineDraft'])->name('projects.git.combine-draft');
        Route::post('projects/{project}/git/combine', [ProjectGitController::class, 'combine'])->name('projects.git.combine');
        Route::post('projects/{project}/git/pull-request', [ProjectGitController::class, 'pullRequest'])->name('projects.git.pull-request');
        Route::post('projects/{project}/git/push', [ProjectGitController::class, 'push'])->name('projects.git.push');
        Route::post('projects/{project}/git/pull', [ProjectGitController::class, 'pull'])->name('projects.git.pull');
        Route::get('projects/{project}/pull-requests', [ProjectPullRequestController::class, 'page'])->name('projects.pull-requests');
        Route::get('projects/{project}/pulls', [ProjectPullRequestController::class, 'index'])->name('projects.pulls.index');
        Route::patch('projects/{project}/pulls/settings', [ProjectPullRequestController::class, 'settings'])->name('projects.pulls.settings');
        Route::get('projects/{project}/pulls/{number}', [ProjectPullRequestController::class, 'show'])->whereNumber('number')->name('projects.pulls.show');
        Route::get('projects/{project}/pulls/{number}/commits', [ProjectPullRequestController::class, 'commits'])->whereNumber('number')->name('projects.pulls.commits');
        Route::get('projects/{project}/pulls/{number}/files', [ProjectPullRequestController::class, 'files'])->whereNumber('number')->name('projects.pulls.files');
        Route::get('projects/{project}/pulls/{number}/checks', [ProjectPullRequestController::class, 'checks'])->whereNumber('number')->name('projects.pulls.checks');
        Route::get('projects/{project}/pulls/{number}/checks/{check}/log', [ProjectPullRequestController::class, 'log'])->whereNumber('number')->where('check', '(run|status)-\d+')->name('projects.pulls.log');
        Route::post('projects/{project}/pulls/{number}/task', [ProjectPullRequestController::class, 'checkOut'])->whereNumber('number')->name('projects.pulls.check-out');
        Route::post('projects/{project}/pulls/{number}/fix', [ProjectPullRequestController::class, 'fix'])->whereNumber('number')->name('projects.pulls.fix');
        // Review comments (GIT-031).
        Route::post('projects/{project}/pulls/{number}/address', [PullRequestReviewController::class, 'address'])->whereNumber('number')->name('projects.pulls.address');
        Route::post('projects/{project}/pulls/{number}/threads/apply', [PullRequestReviewController::class, 'apply'])->whereNumber('number')->name('projects.pulls.threads.apply');
        Route::post('projects/{project}/pulls/{number}/threads/reply', [PullRequestReviewController::class, 'reply'])->whereNumber('number')->name('projects.pulls.threads.reply');
        Route::post('projects/{project}/pulls/{number}/threads/resolve', [PullRequestReviewController::class, 'resolve'])->whereNumber('number')->name('projects.pulls.threads.resolve');
        Route::patch('projects/{project}/review-replies/{reply}', [PullRequestReviewController::class, 'update'])->name('projects.review-replies.update');
        Route::post('projects/{project}/review-replies/{reply}/post', [PullRequestReviewController::class, 'post'])->name('projects.review-replies.post');
        Route::delete('projects/{project}/review-replies/{reply}', [PullRequestReviewController::class, 'discard'])->name('projects.review-replies.discard');
        Route::get('projects/{project}/secrets', [ProjectSecretController::class, 'index'])->name('projects.secrets.index');
        Route::get('projects/{project}/secrets/value', [ProjectSecretController::class, 'show'])->name('projects.secrets.show');
        Route::post('projects/{project}/secrets', [ProjectSecretController::class, 'store'])->name('projects.secrets.store');
        Route::put('projects/{project}/secrets', [ProjectSecretController::class, 'update'])->name('projects.secrets.update');
        Route::delete('projects/{project}/secrets', [ProjectSecretController::class, 'destroy'])->name('projects.secrets.destroy');
        Route::get('projects/{project}/storage', [ProjectStorageController::class, 'index'])->name('projects.storage.index');
        Route::post('projects/{project}/storage', [ProjectStorageController::class, 'store'])->name('projects.storage.store');
        Route::delete('projects/{project}/storage/{bucket}', [ProjectStorageController::class, 'destroy'])->name('projects.storage.destroy');
        Route::get('projects/{project}/storage/{bucket}/objects', [ProjectStorageController::class, 'objects'])->name('projects.storage.objects');
        Route::post('projects/{project}/storage/{bucket}/objects', [ProjectStorageController::class, 'upload'])->name('projects.storage.upload');
        Route::delete('projects/{project}/storage/{bucket}/objects', [ProjectStorageController::class, 'destroyObject'])->name('projects.storage.objects.destroy');
        Route::post('projects/{project}/storage/{bucket}/move', [ProjectStorageController::class, 'move'])->name('projects.storage.move');
        Route::get('projects/{project}/storage/{bucket}/download', [ProjectStorageController::class, 'download'])->name('projects.storage.download');
        Route::post('projects/{project}/storage/{bucket}/zip', [ProjectStorageController::class, 'zip'])->name('projects.storage.zip');
        Route::post('projects/{project}/storage/{bucket}/folders', [ProjectStorageController::class, 'folder'])->name('projects.storage.folder');
        Route::post('projects/{project}/storage/{bucket}/agent', [ProjectStorageController::class, 'agent'])->name('projects.storage.agent');
        Route::get('projects/{project}/developer/networking', [ProjectDeveloperController::class, 'networking'])->name('projects.developer.networking');
        Route::get('projects/{project}/developer/usage', [ProjectDeveloperController::class, 'usage'])->name('projects.developer.usage');
        Route::get('projects/{project}/developer/storage', [ProjectDeveloperController::class, 'storage'])->name('projects.developer.storage');
        Route::get('projects/{project}/developer/ssh', [ProjectDeveloperController::class, 'ssh'])->name('projects.developer.ssh');
        // Tools → This computer (DESK-006..010).
        Route::get('projects/{project}/computer', [ProjectComputerController::class, 'show'])->name('projects.computer.show');
        Route::put('projects/{project}/network', [ProjectComputerController::class, 'network'])->name('projects.computer.network');
        Route::put('projects/{project}/device', [ProjectComputerController::class, 'device'])->name('projects.computer.device');
        Route::get('ssh-keys', [SshKeyController::class, 'index'])->name('ssh-keys.index');
        Route::post('ssh-keys', [SshKeyController::class, 'store'])->name('ssh-keys.store');
        Route::delete('ssh-keys/{sshKey}', [SshKeyController::class, 'destroy'])->name('ssh-keys.destroy');
        Route::patch('projects/{project}/agent', [ProjectAgentController::class, 'update'])->name('projects.agent.update');
        Route::get('projects/{project}/claude-login', [ClaudeLoginController::class, 'show'])->middleware('throttle:claude-login')->name('projects.claude-login.show');
        Route::post('projects/{project}/claude-login/resume', [ClaudeLoginController::class, 'resume'])->middleware('throttle:claude-login')->name('projects.claude-login.resume');
        Route::post('projects/{project}/claude-login/start', [ClaudeLoginController::class, 'start'])->middleware('throttle:claude-login')->name('projects.claude-login.start');
        Route::post('projects/{project}/claude-login/code', [ClaudeLoginController::class, 'code'])->middleware('throttle:claude-login')->name('projects.claude-login.code');
        Route::patch('projects/{project}/agent/autofix', [ProjectAgentController::class, 'autofix'])->name('projects.agent.autofix');
        Route::post('projects/{project}/agent/stop', [ProjectAgentController::class, 'stop'])->name('projects.agent.stop');
        Route::delete('projects/{project}/messages/{message}', [ProjectMessageController::class, 'destroy'])->name('projects.messages.destroy');
        Route::get('projects/{project}/board', [TaskController::class, 'index'])->name('projects.board');
        Route::get('projects/{project}/tasks/new', [TaskController::class, 'create'])->name('projects.tasks.create');
        Route::get('projects/{project}/tasks/start-points', [TaskController::class, 'startPoints'])->name('projects.tasks.start-points');
        Route::post('projects/{project}/tasks', [TaskController::class, 'store'])->middleware(RefuseLinkedChanges::class.':local')->name('projects.tasks.store');
        Route::get('projects/{project}/tasks/{task}', [TaskController::class, 'show'])->scopeBindings()->name('projects.tasks.show');
        Route::patch('projects/{project}/tasks/{task}', [TaskController::class, 'update'])->scopeBindings()->name('projects.tasks.update');
        Route::delete('projects/{project}/tasks/{task}', [TaskController::class, 'destroy'])->scopeBindings()->name('projects.tasks.destroy');
        Route::post('projects/{project}/tasks/{task}/messages', [TaskMessageController::class, 'store'])->middleware(RefuseLinkedChanges::class.':task')->middleware(RefuseLinkedChanges::class.':local')->scopeBindings()->name('projects.tasks.messages.store');
        Route::delete('projects/{project}/tasks/{task}/messages/{message}', [TaskMessageController::class, 'destroy'])->name('projects.tasks.messages.destroy');
        Route::post('projects/{project}/tasks/{task}/stop', [TaskMessageController::class, 'stop'])->scopeBindings()->name('projects.tasks.stop');
        Route::post('projects/{project}/tasks/{task}/apply', [TaskController::class, 'apply'])->middleware(RefuseLinkedChanges::class.':task')->scopeBindings()->name('projects.tasks.apply');
        Route::post('projects/{project}/tasks/{task}/update-from-main', [TaskController::class, 'updateFromMain'])->middleware(RefuseLinkedChanges::class.':task')->scopeBindings()->name('projects.tasks.update-from-main');
        Route::patch('projects/{project}/tasks/{task}/agent', [TaskAgentController::class, 'update'])->scopeBindings()->name('projects.tasks.agent.update');
        Route::post('projects/{project}/tasks/{task}/pull-request/push', [TaskController::class, 'pushPullRequest'])->scopeBindings()->name('projects.tasks.pull-request.push');
        Route::post('projects/{project}/tasks/{task}/pull-request/pull', [TaskController::class, 'pullPullRequest'])->scopeBindings()->name('projects.tasks.pull-request.pull');
        Route::post('projects/{project}/tasks/{task}/pull-request', [TaskController::class, 'openPullRequest'])->scopeBindings()->name('projects.tasks.pull-request.open');
        Route::post('projects/{project}/tasks/{task}/preview-link', [TaskController::class, 'newPreviewLink'])->middleware(RefuseLinkedChanges::class.':local')->scopeBindings()->name('projects.tasks.preview-link');
        Route::post('projects/{project}/tasks/{task}/copy/retry', [TaskController::class, 'retryCopy'])->scopeBindings()->name('projects.tasks.copy.retry');
        Route::get('agent-models', [AgentModelController::class, 'index'])->name('agent-models.index');
        Route::put('agent-models/favorites', [AgentModelController::class, 'favorite'])->name('agent-models.favorite');
        Route::post('projects/{project}/publication', [ProjectPublicationController::class, 'store'])->middleware(RefuseLinkedChanges::class.':local')->name('projects.publication.store');
        Route::delete('projects/{project}/publication', [ProjectPublicationController::class, 'destroy'])->name('projects.publication.destroy');
        Route::delete('projects/{project}/hosting', [ProjectHostingController::class, 'destroy'])->name('projects.hosting.destroy');
        Route::patch('projects/{project}/hosting', [ProjectHostingController::class, 'update'])->name('projects.hosting.update');
        Route::post('projects/{project}/hosting/move-to-postgres', [ProjectHostingController::class, 'moveToPostgres'])->name('projects.hosting.move-to-postgres');
        Route::post('projects/{project}/hosting/deployments/{deployment}/roll-back', [ProjectHostingController::class, 'rollBack'])->scopeBindings()->name('projects.hosting.roll-back');
    });

    Route::get('usage', [UsageController::class, 'index'])->name('usage.index');

    // Another organization, owned by its maker, on the hosted install (ORG-003).
    Route::post('organizations', [OrganizationController::class, 'store'])->name('organizations.store');
    // One that verified the domain of the user's email (ORG-008). Not under `o/{organization}`, which is for members.
    Route::post('organizations/{joinable:slug}/join', JoinOrganizationController::class)->name('organizations.join');

    // An organization's settings, members, usage, invites and groups (ORG-004, ORG-005). Anything from another
    // organization is a 404.
    Route::prefix('o/{organization}')->group(function () {
        Route::get('settings', [OrganizationController::class, 'edit'])->name('organizations.edit');
        Route::get('settings/members', [OrganizationMemberController::class, 'index'])->name('organizations.members.index');
        Route::get('settings/secrets', [OrganizationSecretController::class, 'index'])->name('organizations.secrets.index');
        Route::get('settings/hosting', [OrganizationHostingController::class, 'index'])->name('organizations.hosting.index');
        Route::patch('/', [OrganizationController::class, 'update'])->name('organizations.update');
        Route::put('task-copies', [OrganizationController::class, 'updateTaskCopies'])->name('organizations.task-copies.update');
        Route::patch('members/{user}', [OrganizationMemberController::class, 'update'])->name('organizations.members.update');
        Route::delete('members/{user}', [OrganizationMemberController::class, 'destroy'])->name('organizations.members.destroy');
        Route::get('usage', [UsageController::class, 'organization'])->name('organizations.usage');
        Route::get('logo', [OrganizationController::class, 'logo'])->name('organizations.logo');
        Route::post('logo', [OrganizationController::class, 'storeLogo'])->name('organizations.logo.store');
        Route::delete('logo', [OrganizationController::class, 'destroyLogo'])->name('organizations.logo.destroy');
        Route::put('hosting/{provider}', [OrganizationHostingController::class, 'update'])->name('organizations.hosting.update');
        Route::delete('hosting/{provider}', [OrganizationHostingController::class, 'destroy'])->name('organizations.hosting.destroy');
        Route::post('secrets', [OrganizationSecretController::class, 'store'])->name('organizations.secrets.store');
        Route::put('secrets/{secret}', [OrganizationSecretController::class, 'update'])->name('organizations.secrets.update');
        Route::delete('secrets/{secret}', [OrganizationSecretController::class, 'destroy'])->name('organizations.secrets.destroy');
        Route::post('domains', [OrganizationDomainController::class, 'store'])->name('organizations.domains.store');
        Route::post('domains/{domain}/verify', [OrganizationDomainController::class, 'verify'])->name('organizations.domains.verify');
        Route::delete('domains/{domain}', [OrganizationDomainController::class, 'destroy'])->name('organizations.domains.destroy');

        // The organization's Apps page (APPS-001..003): open without an AI connection, like the apps themselves.
        Route::get('apps', [AppController::class, 'index'])->name('apps.index');
        Route::patch('apps/{project}', [AppController::class, 'update'])->name('apps.update');
        Route::put('apps/{project}/pin', [AppController::class, 'pin'])->name('apps.pin');
        Route::delete('apps/{project}/pin', [AppController::class, 'unpin'])->name('apps.unpin');

        // Everyone in it must use two-factor sign-in (AUTH-004).
        Route::put('two-factor', [OrganizationController::class, 'updateTwoFactor'])->name('organizations.two-factor.update');

        // The user's own computer (CMP-001): only theirs, made the first time they open it.
        Route::put('computers', [OrganizationController::class, 'updateComputers'])->name('organizations.computers.update');
        Route::get('computer', [ComputerController::class, 'show'])->name('computers.show');
        Route::post('computer/retry', [ComputerController::class, 'retry'])->name('computers.retry');
        Route::post('computer/restart', [ComputerController::class, 'restart'])->name('computers.restart');
        Route::delete('computer', [ComputerController::class, 'destroy'])->name('computers.destroy');

        // The user's own Shell (DRIVE-006): only theirs, made the first time they open it.
        Route::get('shell', [ShellController::class, 'show'])->name('shells.show');
        Route::post('shell/retry', [ShellController::class, 'retry'])->name('shells.retry');
        Route::delete('shell', [ShellController::class, 'destroy'])->name('shells.destroy');

        // Drive (DRIVE-001, DRIVE-002): My Drive, the organization's and the user's groups' drives.
        Route::prefix('drive')->group(function () {
            Route::get('/', [DriveController::class, 'index'])->name('drive.index');
            Route::post('uploads', [DriveController::class, 'startUpload'])->name('drive.uploads.store');
            Route::put('uploads/parts/{part}', [DriveController::class, 'uploadPart'])->whereNumber('part')->name('drive.uploads.part');
            Route::patch('items/{item}', [DriveController::class, 'update'])->name('drive.items.update');
            Route::delete('items/{item}', [DriveController::class, 'destroy'])->name('drive.items.destroy');
            Route::post('items/{item}/restore', [DriveController::class, 'restore'])->name('drive.items.restore');
            Route::delete('items/{item}/purge', [DriveController::class, 'purge'])->name('drive.items.purge');
            Route::get('items/{item}/download', [DriveController::class, 'download'])->name('drive.items.download');
            Route::get('items/{item}/view', [DriveController::class, 'view'])->name('drive.items.view');
            Route::get('items/{item}/text', [DriveController::class, 'text'])->name('drive.items.text');
            Route::put('items/{item}/text', [DriveController::class, 'saveText'])->name('drive.items.text.update');
            Route::get('{space}/folders', [DriveController::class, 'folders'])->name('drive.folders');
            Route::post('{space}/folders', [DriveController::class, 'storeFolder'])->name('drive.folders.store');
            Route::post('{space}/files', [DriveController::class, 'storeFile'])->name('drive.files.store');
            Route::delete('{space}/trash', [DriveController::class, 'emptyTrash'])->name('drive.trash.destroy');
            Route::get('{space}/{folder?}', [DriveController::class, 'show'])->whereNumber('folder')->name('drive.show');
        });

        Route::get('invitations', [InvitationController::class, 'index'])->name('invitations.index');
        Route::post('invitations', [InvitationController::class, 'store'])->name('invitations.store');
        Route::delete('invitations/{invitation}', [InvitationController::class, 'destroy'])->name('invitations.destroy');

        Route::resource('groups', GroupController::class)->except(['create', 'edit']);
        Route::post('groups/{group}/members', [GroupMemberController::class, 'store'])->name('groups.members.store');
        Route::patch('groups/{group}/members/{user}', [GroupMemberController::class, 'update'])->name('groups.members.update');
        Route::delete('groups/{group}/members/{user}', [GroupMemberController::class, 'destroy'])->name('groups.members.destroy');
    });

    Route::middleware('can:manage-users')->group(function () {
        Route::get('users', [UserController::class, 'index'])->name('users.index');
        Route::get('users/{user}', [UserController::class, 'show'])->name('users.show');
        Route::post('users/{user}/sign-out', [UserController::class, 'signOut'])->name('users.sign-out');
        Route::delete('users/{user}/two-factor', [UserController::class, 'resetTwoFactor'])->name('users.two-factor.destroy');
        Route::post('users/{user}/impersonate', [ImpersonationController::class, 'store'])->name('users.impersonate');
        Route::patch('users/{user}', [UserController::class, 'update'])->name('users.update');
    });

    // Install-wide settings (ADMIN-001 to ADMIN-006).
    Route::middleware('can:administer')->prefix('admin')->name('admin.')->group(function () {
        Route::get('organizations', [AdminOrganizationController::class, 'index'])->name('organizations.index');

        Route::get('general', [BrandingController::class, 'edit'])->name('general.edit');
        Route::patch('general', [BrandingController::class, 'update'])->name('general.update');
        Route::post('general/logo', [BrandingController::class, 'storeLogo'])->name('general.logo.store');
        Route::delete('general/logo', [BrandingController::class, 'destroyLogo'])->name('general.logo.destroy');

        Route::get('sandboxes', [SandboxProviderController::class, 'index'])->name('sandboxes.index');
        Route::put('sandboxes/order', [SandboxProviderController::class, 'reorder'])->name('sandboxes.reorder');
        Route::put('sandboxes/task-copies', [SandboxProviderController::class, 'taskCopies'])->name('sandboxes.task-copies');
        Route::post('sandboxes/moves/{move}/retry', [SandboxMoveController::class, 'retry'])->name('sandboxes.moves.retry');
        Route::post('sandboxes/moves/{move}/restore', [SandboxMoveController::class, 'restore'])->name('sandboxes.moves.restore');
        Route::delete('sandboxes/moves/{move}', [SandboxMoveController::class, 'dismiss'])->name('sandboxes.moves.dismiss');
        Route::put('sandboxes/{provider}', [SandboxProviderController::class, 'update'])->name('sandboxes.update');

        Route::get('hosting', [HostingProviderController::class, 'index'])->name('hosting.index');
        Route::put('hosting/{provider}', [HostingProviderController::class, 'update'])->name('hosting.update');

        Route::get('monitoring', [ServerMonitoringController::class, 'show'])->name('monitoring.show');

        Route::get('server', [ServerController::class, 'edit'])->name('server.edit');
        Route::put('server', [ServerController::class, 'update'])->name('server.update');

        Route::get('backups', [DatabaseBackupController::class, 'index'])->name('backups.index');
        Route::put('backups', [DatabaseBackupController::class, 'update'])->name('backups.update');
        Route::post('backups', [DatabaseBackupController::class, 'store'])->name('backups.store');
        Route::get('backups/{backup}', [DatabaseBackupController::class, 'download'])->name('backups.download');
        Route::delete('backups/{backup}', [DatabaseBackupController::class, 'destroy'])->name('backups.destroy');
        Route::post('backups/{backup}/restore', [DatabaseBackupController::class, 'restore'])->name('backups.restore');

        // Projects the hosted install's abuse check held for review (ADMIN-006).
        Route::get('reviews', [AbuseReviewController::class, 'index'])->name('reviews.index');
        Route::post('reviews/{review}/approve', [AbuseReviewController::class, 'approve'])->name('reviews.approve');
        Route::post('reviews/{review}/take-down', [AbuseReviewController::class, 'takeDown'])->name('reviews.take-down');
    });
});

require __DIR__.'/settings.php';

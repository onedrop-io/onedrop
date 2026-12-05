<?php

namespace App\Providers;

use App\Actions\Auth\AppleProvider;
use App\Enums\SocialProvider;
use App\Marketing\Media;
use App\Models\Impersonation;
use App\Models\Organization;
use App\Models\SystemSetting;
use App\Models\User;
use App\Sandbox\Agents\AgentRunner;
use App\Sandbox\Gateway;
use App\Sandbox\Providers\BlaxelSandboxProvider;
use App\Sandbox\Providers\DeviceSandboxProvider;
use App\Sandbox\Providers\DockerSandboxProvider;
use App\Sandbox\Providers\E2bSandboxProvider;
use App\Sandbox\Providers\FakeSandboxProvider;
use App\Sandbox\Providers\RoutingSandboxProvider;
use App\Sandbox\Providers\RuntimeSandboxProvider;
use App\Sandbox\Publishing\FakePublisher;
use App\Sandbox\Publishing\Publisher;
use App\Sandbox\Publishing\TailscalePublisher;
use App\Sandbox\SandboxCallback;
use App\Sandbox\SandboxProvider;
use App\Sandbox\SandboxWaitLimit;
use App\Sandbox\SystemConfig;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\Verified;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\DevCommands;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use InvalidArgumentException;
use SocialiteProviders\Manager\SocialiteWasCalled;
use SocialiteProviders\Microsoft\Provider as MicrosoftProvider;
use Symfony\Component\Process\ExecutableFinder;

class AppServiceProvider extends ServiceProvider
{
    /**
     * How many times a job is handed out before the queue gives up on it, restarts included: enough for a long job
     * (a task's copy takes up to 55 minutes) through a run of deploys.
     */
    public const RESTARTED_JOB_DELIVERIES = 10;

    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(AgentRunner::class, fn ($app) => $app->make(config('sandbox.agent')));
        $this->app->singleton(Media::class, fn () => Media::fromConfig());

        $this->app->bind(Gateway::class, fn () => new Gateway(config('sandbox.gateway_domain'), config('sandbox.gateway_secret')));

        // A web request's limit on waiting for the sandbox provider; reset between queue jobs.
        $this->app->scoped(SandboxWaitLimit::class);

        // New sandboxes go to the configured provider; each existing one keeps its own (see RoutingSandboxProvider).
        $this->app->singleton(SandboxProvider::class, function () {
            $providers = [
                'docker' => fn () => new DockerSandboxProvider(config('sandbox.providers.docker')),
                'blaxel' => fn () => new BlaxelSandboxProvider(config('sandbox.providers.blaxel')),
                'runtime' => fn () => new RuntimeSandboxProvider(config('sandbox.providers.runtime')),
                // Private previews need the Cloudflare Worker gateway, which sends their token as E2B's header.
                'e2b' => fn () => new E2bSandboxProvider([
                    'api_key' => config('sandbox.providers.e2b.api_key'),
                    'url' => config('sandbox.providers.e2b.url'),
                    'domain' => config('sandbox.providers.e2b.domain'),
                    'image' => config('sandbox.providers.e2b.image'),
                    'nested_docker' => config('sandbox.providers.e2b.nested_docker'),
                    'source_image' => config('sandbox.providers.e2b.source_image'),
                    'vcpu' => config('sandbox.providers.e2b.vcpu'),
                    'memory_mib' => config('sandbox.providers.e2b.memory_mib'),
                    'disk_mib' => config('sandbox.providers.e2b.disk_mib'),
                    'private_previews' => filled(config('sandbox.gateway_domain')) && filled(config('sandbox.gateway_secret')),
                ]),
                // Only for projects moved to a computer (DESK-010); never an install's provider for new projects.
                'device' => fn () => new DeviceSandboxProvider([
                    'image' => config('sandbox.providers.device.image'),
                    'relay_url' => config('sandbox.providers.device.relay_url'),
                    'timeout' => config('sandbox.providers.device.timeout'),
                    'stop_after_minutes' => config('sandbox.providers.device.stop_after_minutes'),
                    'gateway_domain' => config('sandbox.gateway_domain'),
                    'gateway_secret' => config('sandbox.gateway_secret'),
                ]),
            ];
            $provider = config('sandbox.provider');

            return match (true) {
                $provider === 'fake' => new FakeSandboxProvider,
                isset($providers[$provider]) => new RoutingSandboxProvider($providers, $provider),
                default => throw new InvalidArgumentException("Sandbox provider [{$provider}] isn't implemented yet. Use \"docker\", \"blaxel\", \"runtime\", \"e2b\" or add a provider in app/Sandbox/Providers."),
            };
        });

        $this->app->singleton(Publisher::class, fn () => match ($publisher = config('sandbox.publisher')) {
            'tailscale' => new TailscalePublisher(config('sandbox.tailscale'), config('sandbox.proxy_port')),
            'fake' => new FakePublisher,
            default => throw new InvalidArgumentException("Publisher [{$publisher}] doesn't exist. Use \"tailscale\"."),
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();

        // Settings admins saved in the app win over `.env` (ADMIN-001, ADMIN-002).
        SystemSetting::flush();
        SystemConfig::apply();
        Queue::before(fn () => SystemConfig::refresh());
        Queue::createPayloadUsing(fn ($connection, $queue, array $payload): array => self::runAgainAfterRestart($payload));

        // `/o/{organization}` addresses (ORG-002). Bound explicitly: controllers take it from ResolveOrganization.
        Route::model('organization', Organization::class);

        Gate::define('manage-users', fn (User $user): bool => $user->is_admin);
        Gate::define('administer', fn (User $user): bool => $user->is_admin);

        // Each chat checks its Claude sign-in every few seconds while signed out (AI-005); a bucket per chat, so several open
        // chats don't use each other's up (or the user's shared one) and lose the "Sign in to Claude" button.
        RateLimiter::for('claude-login', fn (Request $request): Limit => Limit::perMinute(60)->by(
            $request->user()?->id.'|'.$request->route()?->originalParameter('project').'|'.$request->input('task'),
        ));

        // When and how each person last signed in, for admins (USR-002). Remember-me cookies picking a session back up aren't a sign-in.
        Event::listen(function (Login $event): void {
            $request = request();
            $method = match ($request->route()?->getName()) {
                'login.store', 'register.store' => 'password',
                'passkey.login' => 'passkey',
                'social.callback' => $request->route('provider') instanceof SocialProvider ? $request->route('provider')->value : null,
                'two-factor.login.store' => $request->session()->pull('login.method', 'password'),
                default => null,
            };

            if ($method !== null && $event->user instanceof User) {
                $event->user->forceFill(['last_login_at' => now(), 'last_login_method' => $method])->saveQuietly();
            }

            // The password was typed just now, so setting up a required two-factor sign-in (AUTH-004) right after
            // doesn't ask for it again.
            if (in_array($request->route()?->getName(), ['login.store', 'register.store'], true) && $request->hasSession()) {
                $request->session()->put('auth.password_confirmed_at', time());
            }
        });

        // Signing out while impersonating ends it too (USR-003).
        Event::listen(function (Logout $event): void {
            if (request()->hasSession() && ($id = request()->session()->pull(Impersonation::SESSION_KEY))) {
                Impersonation::query()->whereKey($id)->first()?->end();
            }
        });

        // Verifying an email at an organization's verified domain joins that organization (ORG-008).
        Event::listen(function (Verified $event): void {
            if ($event->user instanceof User) {
                $event->user->joinOrganizationByEmailDomain();
            }
        });

        Event::listen(fn (SocialiteWasCalled $event) => $event->extendSocialite('microsoft', MicrosoftProvider::class));
        Event::listen(fn (SocialiteWasCalled $event) => $event->extendSocialite('apple', AppleProvider::class));

        // `composer run dev` runs the scheduler too, so idle Docker sandboxes are suspended locally (SBX-007).
        DevCommands::artisan('schedule:work', 'scheduler');

        // And a worker of its own for agent turns, so a message isn't stuck behind a task's copy (AGT-001).
        if (is_string($queue = config('queue.agents')) && $queue !== '') {
            DevCommands::artisan("queue:listen --queue={$queue} --tries=1 --timeout=0", 'agents');
        }

        // And a public tunnel, so sandboxes in the cloud can report back to this machine (SBX-015).
        if (app()->runningInConsole() && ! app()->runningUnitTests() && ! SandboxCallback::isPublic((string) config('sandbox.callback_url')) && (new ExecutableFinder)->find('cloudflared')) {
            DevCommands::artisan('sandbox:tunnel', 'tunnel');
        }
    }

    /**
     * A job whose worker was stopped partway (a deploy replaces every worker) is handed out again, and runs again from
     * the start instead of failing as "attempted too many times" (ADMIN-010). A job's tries count only tries that end
     * in an error or its timeout; deliveries after a restart don't, up to RESTARTED_JOB_DELIVERIES.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function runAgainAfterRestart(array $payload): array
    {
        $tries = $payload['maxTries'] ?? null;

        // Unlimited tries, or a job that keeps trying until a time, already survives a restart.
        if ($tries === 0 || ($payload['retryUntil'] ?? null) !== null) {
            return [];
        }

        $tries = max(1, (int) $tries);

        return [
            'maxTries' => max($tries, self::RESTARTED_JOB_DELIVERIES),
            'maxExceptions' => $payload['maxExceptions'] ?? $tries,
            // A one-try job that runs out of time fails, as it always has; it isn't handed out again.
            'failOnTimeout' => ($payload['failOnTimeout'] ?? false) || $tries === 1,
        ];
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}

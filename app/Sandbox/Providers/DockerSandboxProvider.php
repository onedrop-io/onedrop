<?php

namespace App\Sandbox\Providers;

use App\Sandbox\ExecResult;
use App\Sandbox\ForksSandboxes;
use App\Sandbox\SandboxException;
use App\Sandbox\SandboxGone;
use App\Sandbox\SandboxProvider;
use App\Sandbox\SandboxSpec;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/**
 * Local Docker containers, for development and laptop demos.
 */
class DockerSandboxProvider implements ForksSandboxes, SandboxProvider
{
    /**
     * Label put on every container so they can be found and cleaned up.
     */
    public const LABEL = 'onedrop.sandbox';

    /** Where App Storage lives inside the sandbox; backed by a host folder when storage_path is set. */
    public const STORAGE_MOUNT = '/data/storage';

    /**
     * Where Claude Code's sign-in was shared from one host folder per user until each person's home folder followed them
     * instead (DRIVE-005); a container that still mounts it is recreated, files kept.
     */
    public const LEGACY_CLAUDE_MOUNT = '/data/claude';

    /** Where the sandbox's own Docker keeps its data (SBX-008): a volume of its own, deleted with the container. */
    public const DOCKER_MOUNT = '/var/lib/docker';

    /** Copies a container path ($1, which may be stopped) into a host folder ($2). */
    public const COPY_OUT = 'set -o pipefail; docker cp "$1" - | tar -x -C "$2"';

    /** Copies a host folder ($1) into a running container ($2) at a path ($3). COPYFILE_DISABLE keeps macOS's ._ files out. */
    public const COPY_IN = 'set -o pipefail; tar -c -C "$1" . | docker exec -i -u root "$2" tar -x -C "$3"';

    /** Copies a host folder ($1) into a running container ($2) at a path ($3) as root, owned by root. */
    public const INSTALL = 'set -o pipefail; tar -c -C "$1" . | docker exec -i -u root "$2" tar -x --no-same-owner -C "$3"';

    /** The images forks run from (TASK-008), one per fork. */
    public const FORK_IMAGE = 'onedrop-fork';

    /** On a fork's container: the id of the sandbox image its source was made from. */
    public const BASE_IMAGE_LABEL = 'onedrop.base_image';

    /** Longest copying a container's files or its Docker's data may take. */
    public const FORK_SECONDS = 1800;

    /** Seconds a stopping container gets to exit by itself before it's killed. */
    public const STOP_SECONDS = 5;

    /**
     * @param  array{image: string, memory: string, cpus: string, host: ?string, runtime?: ?string, nested_docker?: ?string, network?: ?string, reach?: ?string, storage_path?: ?string}  $config
     */
    public function __construct(protected array $config) {}

    public function create(SandboxSpec $spec): string
    {
        $id = $this->container($spec, $this->config['image']);
        $this->ownStorage($id, $spec);

        return $id;
    }

    /**
     * A new container for $spec from $image, started unless $start is false.
     *
     * @param  array<string, string>  $labels  more labels, after $spec's
     *
     * @throws SandboxException
     */
    protected function container(SandboxSpec $spec, string $image, array $labels = [], bool $start = true): string
    {
        $command = [
            'docker', ...($start ? ['run', '--detach'] : ['create']),
            '--name', $spec->name,
            '--label', self::LABEL.'=1',
            // A real init as PID 1 passes `docker stop` on, so the container stops at once instead of being killed.
            '--init',
            '--memory', $this->config['memory'],
            '--cpus', $this->config['cpus'],
            '--publish', $this->hostBinding($spec->port),
            '--env', "PORT={$spec->port}",
            // Linux Docker doesn't define host.docker.internal; sandboxes use it to report agent events.
            '--add-host', 'host.docker.internal:host-gateway',
        ];

        // A fork's own (TASK-008).
        foreach ($labels as $name => $value) {
            array_push($command, '--label', "{$name}={$value}");
        }

        if (filled($this->config['runtime'] ?? null)) {
            array_push($command, '--runtime', $this->config['runtime']);
        }

        if ($this->runsDocker()) {
            array_push($command, ...$this->dockerArgs());
        }

        if (filled($this->config['network'] ?? null)) {
            array_push($command, '--network', $this->config['network']);
        }

        if ($spec->proxyPort) {
            array_push($command, '--publish', $this->hostBinding($spec->proxyPort), '--env', "PROXY_PORT={$spec->proxyPort}");
        }

        if ($spec->shellPort) {
            array_push($command, '--publish', $this->hostBinding($spec->shellPort), '--env', "SHELL_PORT={$spec->shellPort}");
        }

        if ($spec->sshPort) {
            array_push($command, '--publish', $this->hostBinding($spec->sshPort), '--env', "SSH_PORT={$spec->sshPort}");
        }

        $storage = $this->hostFolder($spec->storageKey, 'storage', 'App Storage');

        if ($storage !== null) {
            array_push($command, '--mount', "type=bind,source={$storage},target=".self::STORAGE_MOUNT);
        }

        // Pass names only; docker reads the values from its own environment so
        // secrets never appear in the process list.
        foreach (array_keys($spec->env) as $name) {
            array_push($command, '--env', $name);
        }

        $command[] = $image;

        $result = Process::env($spec->env)->timeout(60)->run($command);

        if ($result->failed()) {
            throw new SandboxException($this->explain($result));
        }

        return trim($result->output());
    }

    /**
     * A new host folder is owned by the platform's user; let the sandbox user write to it. Best effort: if this fails
     * the sandbox still runs, and App Storage reports that it can't write.
     */
    protected function ownStorage(string $id, SandboxSpec $spec): void
    {
        if ($this->hostFolder($spec->storageKey, 'storage', 'App Storage') !== null) {
            Process::timeout(30)->run(['docker', 'exec', '-u', 'root', $id, 'chown', 'sandbox:sandbox', self::STORAGE_MOUNT]);
        }
    }

    /**
     * Any container here can be forked, running or not.
     */
    public function canFork(string $id): bool
    {
        return Process::timeout(15)->run(['docker', 'inspect', '--format', '{{.Id}}', $id])->successful();
    }

    /**
     * A copy of the container's files (TASK-008): Docker can't copy memory, so its files go into an image (`docker
     * commit`), its own Docker's data into the copy's volume and its App Storage folder into the copy's, all while it's
     * frozen (`docker pause`), so a database in it is copied at one instant, as after a power cut; then it carries on.
     * The copy starts afresh from those files with $spec's settings, as after a restart. The image is the copy's
     * (removed with it); BASE_IMAGE_LABEL keeps the image the source was made from, for isOutdated().
     */
    public function fork(string $id, SandboxSpec $spec): string
    {
        $image = self::FORK_IMAGE.':'.Str::lower(Str::random(12));
        $base = $this->baseImage($id);
        $frozen = false;
        $copy = null;

        try {
            if ($this->state($id) === 'running') {
                $this->docker(['pause', $id]);
                $frozen = true;
            }

            $this->longDocker(['commit', '--pause=false', $id, $image]);
            $copy = $this->container($spec, $image, [self::BASE_IMAGE_LABEL => $base], start: false);
            $from = $this->volume($id, self::DOCKER_MOUNT);
            $to = $this->volume($copy, self::DOCKER_MOUNT);

            if ($from !== null && $to !== null) {
                $this->longDocker(['run', '--rm', '--user', 'root', '--entrypoint', 'cp',
                    '--mount', "type=volume,source={$from},target=/from,readonly",
                    '--mount', "type=volume,source={$to},target=/to",
                    $this->config['image'], '-a', '/from/.', '/to/']);
            }

            $this->copyStorage($id, $spec);
        } catch (SandboxException $e) {
            if ($copy !== null) {
                $this->destroy($copy);
            } else {
                Process::timeout(60)->run(['docker', 'rmi', $image]);
            }

            throw $e;
        } finally {
            if ($frozen) {
                Process::timeout(60)->run(['docker', 'unpause', $id]);
            }
        }

        try {
            $this->docker(['start', $copy]);
            $this->ownStorage($copy, $spec);
            // The source's agents' pid files came along in /tmp; nothing of it runs here.
            $this->exec($copy, ['bash', '-c', ForksSandboxes::AFTER_FORK], root: true);
        } catch (SandboxException $e) {
            $this->destroy($copy);

            throw $e;
        }

        return $copy;
    }

    /**
     * The sandbox image a container was made from, through any forks.
     */
    protected function baseImage(string $id): string
    {
        $result = Process::timeout(15)->run(['docker', 'inspect', '--format', '{{with index .Config.Labels "'.self::BASE_IMAGE_LABEL.'"}}{{.}}{{else}}{{.Image}}{{end}}', $id]);

        if ($result->failed()) {
            throw new SandboxException($this->explain($result));
        }

        return trim($result->output());
    }

    /**
     * The container's state (running, paused, exited…).
     */
    protected function state(string $id): string
    {
        $result = Process::timeout(15)->run(['docker', 'inspect', '--format', '{{.State.Status}}', $id]);

        if ($result->failed()) {
            throw new SandboxException($this->explain($result));
        }

        return trim($result->output());
    }

    /**
     * The name of the volume mounted at $path in the container, if one is.
     */
    protected function volume(string $id, string $path): ?string
    {
        $result = Process::timeout(15)->run(['docker', 'inspect', '--format', '{{range .Mounts}}{{if eq .Type "volume"}}{{println .Destination .Name}}{{end}}{{end}}', $id]);

        foreach (explode("\n", trim($result->output())) as $line) {
            [$mount, $name] = array_pad(explode(' ', $line, 2), 2, '');

            if ($mount === $path && $name !== '') {
                return $name;
            }
        }

        return null;
    }

    /**
     * The source's App Storage host folder into the copy's, when both have one.
     *
     * @throws SandboxException
     */
    protected function copyStorage(string $id, SandboxSpec $spec): void
    {
        $result = Process::timeout(15)->run(['docker', 'inspect', '--format', '{{range .Mounts}}{{if eq .Type "bind"}}{{println .Destination .Source}}{{end}}{{end}}', $id]);
        $from = null;

        foreach (explode("\n", trim($result->output())) as $line) {
            [$mount, $source] = array_pad(explode(' ', $line, 2), 2, '');
            $from = $mount === self::STORAGE_MOUNT ? $source : $from;
        }

        $to = $this->hostFolder($spec->storageKey, 'storage', 'App Storage');

        if ($from === null || $to === null || ! is_dir($from)) {
            return;
        }

        $copied = Process::timeout(self::FORK_SECONDS)->run(['cp', '-Rp', rtrim($from, '/').'/.', $to]);

        if ($copied->failed()) {
            throw new SandboxException("Couldn't copy App Storage: ".strtok(trim($copied->errorOutput()), "\n"));
        }
    }

    /**
     * Run a docker command that may take as long as copying a large app, throwing on failure.
     *
     * @param  list<string>  $args
     */
    protected function longDocker(array $args): void
    {
        $result = Process::timeout(self::FORK_SECONDS)->run(['docker', ...$args]);

        if ($result->failed()) {
            throw new SandboxException($this->explain($result));
        }
    }

    public function start(string $id): void
    {
        $this->wake($id);
    }

    /**
     * Stop the container, keeping its files. It gets STOP_SECONDS to exit by itself; those made before --init ignore
     * the request (bash as PID 1) and are killed then.
     */
    public function pause(string $id): void
    {
        $this->docker(['stop', '--time', (string) self::STOP_SECONDS, $id]);
    }

    /**
     * Freeze the container's processes (docker pause): memory is kept and no CPU is used until wake() (SBX-007).
     */
    public function suspend(string $id): void
    {
        $result = Process::timeout(60)->run(['docker', 'pause', $id]);

        if ($result->failed() && Str::contains($result->errorOutput(), ['No such object', 'No such container'], ignoreCase: true)) {
            throw new SandboxGone("The sandbox's container no longer exists in Docker.");
        }

        // Already paused, or stopped: nothing is running to freeze.
        if ($result->failed() && ! str_contains($result->errorOutput(), 'already paused') && ! str_contains($result->errorOutput(), 'is not running')) {
            throw new SandboxException($this->explain($result));
        }
    }

    /**
     * Docker sandboxes sleep on the platform's say: frozen now, or woken (AwakeReconciler::sweep() freezes the ones
     * whose deadline passed, every 15 seconds).
     */
    public function keepAwakeUntil(string $id, ?CarbonInterface $until): bool
    {
        if ($until === null || ! $until->isFuture()) {
            $this->suspend($id);

            return false;
        }

        return $this->wake($id);
    }

    /**
     * Let a suspended container's processes carry on where they were, or start one that was stopped (by pause(), or
     * outside the app: Docker Desktop, a restart). Docker won't start a paused container, nor exec in either.
     * A container whose host folders were deleted under it is mended too (repairMounts()).
     */
    public function wake(string $id): bool
    {
        $woke = $this->wakeContainer($id);

        return $this->repairMounts($id) || $woke;
    }

    /**
     * Unpause or start the container, saying whether it had to.
     */
    protected function wakeContainer(string $id): bool
    {
        $state = Process::timeout(15)->run(['docker', 'inspect', '--format', '{{.State.Status}}', $id]);

        if ($state->failed()) {
            // Removed outside the app (`docker system prune` deletes every stopped container): nothing left to start.
            if (Str::contains($state->errorOutput(), ['No such object', 'No such container'], ignoreCase: true)) {
                throw new SandboxGone("The sandbox's container no longer exists in Docker.");
            }

            throw new SandboxException($this->explain($state));
        }

        $action = match (trim($state->output())) {
            'paused' => 'unpause',
            'exited', 'created' => 'start',
            default => null,
        };

        if ($action !== null) {
            $this->docker([$action, $id]);
        }

        return $action !== null;
    }

    public function exec(string $id, array $command, array $env = [], bool $detach = false, bool $root = false): ExecResult
    {
        // Docker won't exec in a paused or stopped container, and it isn't woken for it: a read finds it asleep, and work
        // holds it awake first (Sandbox::holding()).
        $result = $this->run($id, $command, $env, $detach, $root);

        return new ExecResult($result->exitCode() ?? 1, $result->output(), $result->errorOutput());
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string>  $env
     */
    protected function run(string $id, array $command, array $env, bool $detach, bool $root = false): ProcessResult
    {
        $args = ['docker', 'exec'];

        if ($detach) {
            $args[] = '--detach';
        }

        if ($root) {
            array_push($args, '-u', 'root');
        }

        foreach (array_keys($env) as $name) {
            array_push($args, '--env', $name);
        }

        return Process::env($env)->timeout(120)->run([...$args, $id, ...$command]);
    }

    public function previewUrl(string $id, int $port): ?string
    {
        // The app runs in a container on the sandbox's network, behind the gateway: reach the sandbox by name.
        if (($this->config['reach'] ?? null) === 'network') {
            $name = $this->containerName($id);

            return $name === null ? null : "http://{$name}:{$port}";
        }

        $result = Process::timeout(15)->run(['docker', 'port', $id, (string) $port]);

        if ($result->failed()) {
            return null;
        }

        // e.g. "127.0.0.1:55012" (first line; IPv6 bindings may follow)
        $binding = explode("\n", trim($result->output()))[0];
        $hostPort = substr($binding, strrpos($binding, ':') + 1);

        return ctype_digit($hostPort) ? "http://{$this->browserHost()}:{$hostPort}" : null;
    }

    /**
     * The host the browser reaches published ports on: the configured one, else the app's own loopback name, so
     * the preview frame is same-site with the page around it (browsers treat localhost and 127.0.0.1 as different
     * sites, which cuts a framed app off from its cookies).
     */
    protected function browserHost(): string
    {
        if (filled($this->config['host'])) {
            return $this->config['host'];
        }

        $appHost = parse_url((string) config('app.url'), PHP_URL_HOST);

        return in_array($appHost, ['localhost', '127.0.0.1'], true) ? $appHost : '127.0.0.1';
    }

    public function checkImage(): void
    {
        if (Process::timeout(15)->run(['docker', 'image', 'inspect', '--format', '{{.Id}}', $this->config['image']])->failed()) {
            throw new SandboxException("The sandbox image [{$this->config['image']}] isn't built yet. Run `php artisan sandbox:build-image`.");
        }
    }

    public function isOutdated(string $id): bool
    {
        $current = Process::timeout(15)->run(['docker', 'image', 'inspect', '--format', '{{.Id}}', $this->config['image']]);
        // A fork runs from an image of its source's files, so the image the source was made from counts.
        $used = Process::timeout(15)->run(['docker', 'inspect', '--format', '{{with index .Config.Labels "'.self::BASE_IMAGE_LABEL.'"}}{{.}}{{else}}{{.Image}}{{end}}', $id]);

        // No image or no container: nothing to update to (or from).
        if ($current->failed() || $used->failed()) {
            return false;
        }

        return trim($current->output()) !== trim($used->output()) || $this->settingsChanged($id);
    }

    public function settingsChanged(string $id): bool
    {
        if (Process::timeout(15)->run(['docker', 'inspect', '--format', '{{.Id}}', $id])->failed()) {
            return false;
        }

        // Made before App Storage moved to a host folder, or while Claude's sign-in was shared from one (until DRIVE-005):
        // recreate it, files kept.
        // Docker inside sandboxes turned on or off (SBX-008): recreate it with (or without) its own Docker.
        return $this->mounts($id, self::DOCKER_MOUNT) !== $this->runsDocker()
            || ($this->runsDocker() && $this->isPrivileged($id) !== (($this->config['nested_docker'] ?? null) === 'privileged'))
            || (filled($this->config['storage_path'] ?? null) && ! $this->mounts($id, self::STORAGE_MOUNT))
            || $this->mounts($id, self::LEGACY_CLAUDE_MOUNT);
    }

    public function copyOut(string $id, string $path, string $directory): void
    {
        // A host folder mounted at this path outlives the container: nothing to carry over.
        if ($this->mounts($id, $path)) {
            return;
        }

        // Docker refuses to unpack a relative symlink that climbs out of the folder it's copying into (`corepack enable`
        // leaves ~/.local/bin/pnpm -> ../../../../usr/lib/...), so take the archive and unpack it with tar instead.
        $result = Process::forever()->run(['bash', '-c', self::COPY_OUT, 'copy-out', "{$id}:{$path}/.", $directory]);

        // A path the sandbox never created (e.g. no App Storage yet) has nothing to copy.
        if ($result->failed() && ! str_contains($result->errorOutput(), 'Could not find the file')) {
            throw new SandboxException($this->explain($result));
        }
    }

    public function copyIn(string $id, string $directory, string $path): void
    {
        $this->docker(['exec', '-u', 'root', $id, 'mkdir', '-p', $path]);
        // Unpacked by the container's own tar, for the same symlinks Docker refuses in copyOut.
        $result = Process::env(['COPYFILE_DISABLE' => '1'])->forever()->run(['bash', '-c', self::COPY_IN, 'copy-in', $directory, $id, $path]);

        if ($result->failed()) {
            throw new SandboxException($this->explain($result));
        }

        // mkdir -p runs as root, so hand back the path and any parents it created under the sandbox user's folders.
        $owned = array_values(array_filter(['/workspace', '/data/storage', '/home/sandbox'], fn (string $root) => str_starts_with($path, $root)));
        $this->docker(['exec', '-u', 'root', $id, 'chown', '-R', 'sandbox:sandbox', ...($owned ?: [$path])]);
    }

    public function installFiles(string $id, string $directory, string $path): bool
    {
        $result = Process::env(['COPYFILE_DISABLE' => '1'])->timeout(120)->run(['bash', '-c', self::INSTALL, 'install', $directory, $id, $path]);

        if ($result->failed()) {
            throw new SandboxException($this->explain($result));
        }

        return true;
    }

    public function destroy(string $id): void
    {
        $image = trim(Process::timeout(15)->run(['docker', 'inspect', '--format', '{{.Config.Image}}', $id])->output());
        // --volumes deletes the sandbox's own Docker data with it (SBX-008).
        $result = Process::timeout(30)->run(['docker', 'rm', '--force', '--volumes', $id]);

        if ($result->failed() && ! str_contains($result->errorOutput(), 'No such container')) {
            throw new SandboxException($this->explain($result));
        }

        // A fork's own image goes with it; one a fork of it still uses stays until that one goes too.
        if (str_starts_with($image, self::FORK_IMAGE.':')) {
            Process::timeout(60)->run(['docker', 'rmi', $image]);
        }
    }

    /**
     * Whether sandboxes get Docker inside them, for projects that run their own Docker Compose (SBX-008).
     */
    protected function runsDocker(): bool
    {
        return in_array($this->config['nested_docker'] ?? 'off', ['privileged', 'runtime'], true);
    }

    /**
     * What `docker run` needs for Docker inside the sandbox: its own volume for Docker's data (overlay on overlay
     * won't unpack images), the signal for start.sh to start it, and --privileged when that's the chosen isolation,
     * which only a local install may use.
     *
     * @return list<string>
     *
     * @throws SandboxException
     */
    protected function dockerArgs(): array
    {
        $args = ['--mount', 'type=volume,target='.self::DOCKER_MOUNT, '--env', 'ONEDROP_DOCKER=1'];

        if (($this->config['nested_docker'] ?? null) !== 'privileged') {
            if (blank($this->config['runtime'] ?? null)) {
                throw new SandboxException('Docker inside sandboxes is set to "runtime", but no container runtime is set. In Settings → Sandboxes → Docker, set one that makes Docker in a container safe (such as sysbox-runc), or choose "privileged" on a local install.');
            }

            return $args;
        }

        if (! app()->environment(['local', 'testing'])) {
            throw new SandboxException('Docker inside sandboxes can only run privileged on a local install. On a server, set a container runtime that makes Docker in a container safe (such as sysbox-runc) and choose "runtime" in Settings → Sandboxes.');
        }

        return ['--privileged', ...$args];
    }

    /**
     * Where Docker publishes a container port: a free host port picked now, so the container keeps it across restarts
     * and its saved addresses stay right; Docker would pick a new one on every start. Behind the gateway ("network"
     * reach) the app may not share the host's ports, so Docker picks, as nothing reaches them by port anyway.
     */
    protected function hostBinding(int $port): string
    {
        if (($this->config['reach'] ?? null) === 'network') {
            return "127.0.0.1::{$port}";
        }

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = $socket ? stream_socket_get_name($socket, false) : false;

        if ($socket) {
            fclose($socket);
        }

        return $address ? '127.0.0.1:'.substr($address, strrpos($address, ':') + 1).":{$port}" : "127.0.0.1::{$port}";
    }

    /**
     * A host folder kept outside the container (<storage_path>/<key>/<name>), created if needed; null when
     * there's no storage_path or key, and the files stay in the container.
     *
     * @throws SandboxException
     */
    protected function hostFolder(?string $key, string $name, string $label): ?string
    {
        $root = $this->config['storage_path'] ?? null;

        if (blank($root) || blank($key)) {
            return null;
        }

        $folder = rtrim($root, '/')."/{$key}/{$name}";

        if (! is_dir($folder) && ! @mkdir($folder, 0755, true)) {
            throw new SandboxException("Couldn't create the {$label} folder {$folder}. Check that the app can write to it.");
        }

        return $folder;
    }

    /**
     * Mend a container whose host folders of ours (under storage_path) were deleted while it had them mounted: make
     * the folders again, and restart the container if any mount is still dead in there. Until then whatever is
     * written to it (a Claude sign-in, App Storage) goes nowhere. On Linux a deleted folder stays mounted with no
     * links (so it's dead even once something makes the folder again); on Docker Desktop it can't be read until the
     * folder is back. Returns whether it restarted. Best effort: the next wake tries again.
     *
     * @throws SandboxException
     */
    protected function repairMounts(string $id): bool
    {
        $root = $this->config['storage_path'] ?? null;

        if (blank($root)) {
            return false;
        }

        $result = Process::timeout(15)->run(['docker', 'inspect', '--format', '{{range .Mounts}}{{if eq .Type "bind"}}{{println .Destination .Source}}{{end}}{{end}}', $id]);

        if ($result->failed()) {
            return false;
        }

        $prefix = rtrim($root, '/').'/';
        $mounts = [];

        foreach (array_filter(explode("\n", trim($result->output()))) as $line) {
            [$mount, $source] = array_pad(explode(' ', $line, 2), 2, '');

            if (str_starts_with($source, $prefix)) {
                $mounts[] = $mount;

                if (! is_dir($source)) {
                    @mkdir($source, 0755, true);
                }
            }
        }

        if ($mounts === []) {
            return false;
        }

        $check = $this->run($id, ['sh', '-c', 'for d; do [ "$(stat -c %h "$d" 2>/dev/null)" -ge 1 ] 2>/dev/null || echo "$d"; done', 'sh', ...$mounts], [], false);
        $dead = array_values(array_intersect($mounts, explode("\n", trim($check->output()))));

        if ($check->failed() || $dead === []) {
            return false;
        }

        $this->docker(['restart', '--time', (string) self::STOP_SECONDS, $id]);

        // A new host folder is owned by the platform's user; let the sandbox user write to it (as create() does).
        foreach ($dead as $mount) {
            Process::timeout(30)->run(['docker', 'exec', '-u', 'root', $id, 'chown', 'sandbox:sandbox', $mount]);
        }

        return true;
    }

    /**
     * The container's name, which Docker's DNS resolves on its networks.
     */
    protected function containerName(string $id): ?string
    {
        $result = Process::timeout(15)->run(['docker', 'inspect', '--format', '{{.Name}}', $id]);
        $name = ltrim(trim($result->output()), '/');

        return $result->successful() && $name !== '' ? $name : null;
    }

    /**
     * Whether the container runs with --privileged.
     */
    protected function isPrivileged(string $id): bool
    {
        $result = Process::timeout(15)->run(['docker', 'inspect', '--format', '{{.HostConfig.Privileged}}', $id]);

        return $result->successful() && trim($result->output()) === 'true';
    }

    /**
     * Whether a host folder is mounted at a path in the container.
     */
    protected function mounts(string $id, string $path): bool
    {
        $result = Process::timeout(15)->run(['docker', 'inspect', '--format', '{{range .Mounts}}{{println .Destination}}{{end}}', $id]);

        return $result->successful() && in_array($path, explode("\n", trim($result->output())), true);
    }

    /**
     * Run a docker command, throwing on failure.
     *
     * @param  list<string>  $args
     */
    protected function docker(array $args): void
    {
        $result = Process::timeout(60)->run(['docker', ...$args]);

        if ($result->failed()) {
            throw new SandboxException($this->explain($result));
        }
    }

    /**
     * Turn docker's stderr into something a user can act on.
     */
    protected function explain(ProcessResult $result): string
    {
        $error = trim($result->errorOutput());

        return match (true) {
            str_contains($error, 'Cannot connect to the Docker daemon'),
            str_contains($error, 'docker daemon is not running') => 'Docker is not running. Start Docker and try again.',
            str_contains($error, 'Unable to find image'),
            str_contains($error, 'pull access denied') => "The sandbox image [{$this->config['image']}] is missing. Run `php artisan sandbox:build-image`.",
            $error === '' => 'Docker failed with no output.',
            default => 'Docker error: '.strtok($error, "\n"),
        };
    }
}

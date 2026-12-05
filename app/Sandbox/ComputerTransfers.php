<?php

namespace App\Sandbox;

use App\Models\Project;
use App\Models\Sandbox;
use App\Sandbox\Providers\DeviceSandboxProvider;

/**
 * Files moving between sandboxes on one computer, or kept there for a project that never leaves it (WT-006, WT-007):
 * the computer's runner holds them and hands out addresses its containers upload to and download from, so task copies,
 * Docker images and snapshots never pass through OneDrop's servers or storage. The `fork` and `snapshot` tools only see
 * addresses, as they do with the snapshot disk's signed links. See docs/plans/worktrees.md, "Transfers that stay on the
 * computer".
 */
class ComputerTransfers
{
    /** How a snapshot layer kept on a computer is written where a disk path would be: computer:<device>:<transfer id>. */
    public const PREFIX = 'computer:';

    public function __construct(protected ?DeviceSandboxProvider $relay = null) {}

    /**
     * The computer a sandbox runs on (DESK-010), or null for one in the cloud.
     */
    public static function deviceOf(?Sandbox $sandbox): ?int
    {
        if ($sandbox?->provider !== 'device' || $sandbox->external_id === null) {
            return null;
        }

        return DeviceSandboxProvider::parse($sandbox->external_id)['device'];
    }

    /**
     * The computer both a sandbox and the project's next sandbox (a task's copy) run on, when they share one.
     */
    public static function sharedDevice(Sandbox $from, Project $project): ?int
    {
        $device = self::deviceOf($from);

        return $device !== null && $project->sandboxProvider() === 'device' && (int) $project->device_id === $device ? $device : null;
    }

    /**
     * Open a transfer of $parts parts on a computer: an upload and a download address for each, in order. A kept one
     * stays until it's closed; any other is deleted by the runner after an hour.
     *
     * @return array{id: string, put: list<string>, get: list<string>}
     *
     * @throws SandboxException
     */
    public function open(int $device, int $parts, bool $keep): array
    {
        $answer = $this->relay()->rpc($device, 'transfers/open', ['parts' => $parts, 'keep' => $keep]);

        return ['id' => $this->id($answer), ...$this->addresses($answer, $parts)];
    }

    /**
     * A transfer's addresses again (a kept snapshot layer's, to restore it later).
     *
     * @return array{put: list<string>, get: list<string>}
     *
     * @throws SandboxException
     */
    public function urls(int $device, string $id): array
    {
        $answer = $this->relay()->rpc($device, 'transfers/urls', ['id' => $id]);

        return $this->addresses($answer, null);
    }

    /**
     * The parts of a transfer that arrived, by index.
     *
     * @return list<int>
     *
     * @throws SandboxException
     */
    public function received(int $device, string $id): array
    {
        $received = $this->relay()->rpc($device, 'transfers/status', ['id' => $id])['received'] ?? null;

        if (! is_array($received)) {
            throw new SandboxException(__('The computer didn\'t say what it received.'));
        }

        return array_values(array_map('intval', array_filter($received, 'is_numeric')));
    }

    /**
     * Delete a transfer and its parts. A computer that can't be reached deletes unkept ones itself within the hour;
     * the error is reported, not thrown, since nothing waits on it.
     */
    public function close(int $device, string $id): void
    {
        try {
            $this->relay()->rpc($device, 'transfers/close', ['id' => $id]);
        } catch (SandboxException $e) {
            report($e);
        }
    }

    public static function path(int $device, string $id): string
    {
        return self::PREFIX."{$device}:{$id}";
    }

    /**
     * The computer and transfer a kept layer's path names, or null for a path on the snapshot disk.
     *
     * @return array{device: int, id: string}|null
     */
    public static function parsePath(string $path): ?array
    {
        if (! str_starts_with($path, self::PREFIX)) {
            return null;
        }

        [$device, $id] = explode(':', substr($path, strlen(self::PREFIX)), 2) + [null, null];

        return is_numeric($device) && is_string($id) && $id !== '' ? ['device' => (int) $device, 'id' => $id] : null;
    }

    /**
     * Close every transfer these paths keep on a computer; returns the paths on the snapshot disk.
     *
     * @param  iterable<string>  $paths
     * @return list<string>
     */
    public function closePaths(iterable $paths): array
    {
        $disk = [];

        foreach ($paths as $path) {
            if ($kept = self::parsePath($path)) {
                $this->close($kept['device'], $kept['id']);
            } else {
                $disk[] = $path;
            }
        }

        return $disk;
    }

    protected function relay(): DeviceSandboxProvider
    {
        return $this->relay ??= DeviceSandboxProvider::fromConfig();
    }

    /**
     * @param  array<string, mixed>  $answer
     *
     * @throws SandboxException
     */
    protected function id(array $answer): string
    {
        $id = $answer['id'] ?? null;

        if (! is_string($id) || ! preg_match('/^[A-Za-z0-9._-]{1,120}$/', $id)) {
            throw new SandboxException(__('The computer didn\'t open a transfer. Its OneDrop app may need updating.'));
        }

        return $id;
    }

    /**
     * @param  array<string, mixed>  $answer
     * @return array{put: list<string>, get: list<string>}
     *
     * @throws SandboxException
     */
    protected function addresses(array $answer, ?int $parts): array
    {
        $lists = [];

        foreach (['put', 'get'] as $kind) {
            $urls = $answer[$kind] ?? null;

            if (! is_array($urls) || ($parts !== null && count($urls) !== $parts) || array_filter($urls, fn ($url) => ! is_string($url) || ! preg_match('#^https?://#', $url)) !== []) {
                throw new SandboxException(__('The computer didn\'t give addresses for the transfer. Its OneDrop app may need updating.'));
            }

            $lists[$kind] = array_values($urls);
        }

        return $lists;
    }
}

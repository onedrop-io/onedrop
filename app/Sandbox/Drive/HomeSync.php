<?php

namespace App\Sandbox\Drive;

use App\Enums\DriveSpaceKind;
use App\Enums\HomeFolder;
use App\Models\DriveItem;
use App\Models\Organization;
use App\Models\Sandbox;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * A person's home folder (DRIVE-005): `~` in the sandboxes of every project they own, kept once per organization as a
 * place in Drive's storage and synced by a second Drive daemon in home mode (docker/sandbox/drive.mjs). Drive's pages
 * never show it.
 */
class HomeSync
{
    /** The daemon's directory, relative to the sandbox user's home: the place is the home itself. */
    public const DIR = '.';

    /** Where Claude Code keeps its sign-in, in Home. */
    public const CLAUDE_CREDENTIALS = ['.claude', '.credentials.json'];

    public function __construct(protected Drive $drive) {}

    /**
     * A person's Home in an organization.
     */
    public function space(User $user, Organization $organization): DriveSpace
    {
        return new DriveSpace(DriveSpaceKind::Home, $organization->id, userId: $user->id, name: 'Home');
    }

    /**
     * What the sandbox syncs of its project owner's Home: the place, and the top-level items it's limited to (null for
     * all of it). A computer or a Shell always gets all of it: only its owner can open it (DRIVE-006). Nothing for a project
     * with Home turned off, or once the owner has left the organization.
     *
     * @return array{key: string, dir: string, only: list<string>|null, space: DriveSpace}|null
     */
    public function placeFor(Sandbox $sandbox): ?array
    {
        $project = $sandbox->project;
        $owner = $project?->user;

        if ($project === null || $owner === null || ! $owner->belongsToOrganization($project->organization)) {
            return null;
        }

        $only = $project->isPersonal() ? null : match ($project->home_folder) {
            HomeFolder::All => null,
            HomeFolder::Some => array_values(array_filter($project->home_items ?? [], 'is_string')),
            HomeFolder::None => [],
        };

        if ($only === []) {
            return null;
        }

        $space = $this->space($owner, $project->organization);

        return ['key' => $space->key(), 'dir' => self::DIR, 'only' => $only, 'space' => $space];
    }

    /**
     * What's at the top of a person's Home, with each one's size (a folder's is everything in it), by name.
     *
     * @return Collection<int, array{id: int, name: string, folder: bool, size: int, updated_at: string|null}>
     */
    public function items(User $user, Organization $organization): Collection
    {
        $items = DriveItem::query()->in($this->space($user, $organization))->live()->get(['id', 'parent_id', 'name', 'is_folder', 'size', 'updated_at']);
        $byId = $items->keyBy('id');
        $sizes = [];

        foreach ($items->where('is_folder', false) as $file) {
            $top = $file;

            for ($depth = 0; $top->parent_id !== null && $depth < 64; $depth++) {
                $parent = $byId->get($top->parent_id);

                if ($parent === null) {
                    continue 2; // Inside a folder in Trash.
                }

                $top = $parent;
            }

            $sizes[$top->id] = ($sizes[$top->id] ?? 0) + $file->size;
        }

        return $items->whereNull('parent_id')
            ->sortBy(fn (DriveItem $item) => mb_strtolower(ltrim($item->name, '.')))
            ->map(fn (DriveItem $item) => [
                'id' => $item->id,
                'name' => $item->name,
                'folder' => $item->is_folder,
                'size' => $sizes[$item->id] ?? 0,
                'updated_at' => $item->updated_at?->toIso8601String(),
            ])
            ->values();
    }

    /**
     * The names at the top of a person's Home.
     *
     * @return list<string>
     */
    public function names(User $user, Organization $organization): array
    {
        return array_values(DriveItem::query()->in($this->space($user, $organization))->live()->whereNull('parent_id')
            ->orderBy('name')->pluck('name')->map(fn (mixed $name): string => (string) $name)->all());
    }

    /**
     * Delete a top-level item from Home; every sandbox removes it on its next sync.
     */
    public function remove(User $user, Organization $organization, int $id): bool
    {
        $item = DriveItem::query()->in($this->space($user, $organization))->live()->whereNull('parent_id')->find($id);

        if ($item === null) {
            return false;
        }

        $this->drive->trash($item, $user);

        return true;
    }

    /**
     * Delete Claude Code's sign-in from every Home the person has (AI-005), when they stop using their subscription.
     */
    public function forgetClaudeSignIn(User $user): void
    {
        [$folder, $file] = self::CLAUDE_CREDENTIALS;

        DriveItem::query()
            ->where('space', DriveSpaceKind::Home)
            ->where('user_id', $user->id)
            ->whereNull('parent_id')
            ->where('name', $folder)
            ->where('is_folder', true)
            ->live()
            ->get()
            ->each(function (DriveItem $claude) use ($file, $user) {
                DriveItem::query()->live()->where('parent_id', $claude->id)->where('name', $file)->get()
                    ->each(fn (DriveItem $credentials) => $this->drive->trash($credentials, $user));
            });
    }
}

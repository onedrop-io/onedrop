<?php

namespace App\Models;

use Database\Factories\SandboxSessionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A stretch of time a sandbox was estimated to run: from the first activity the app saw to the last one plus its
 * provider's idle wait (USAGE-002). Charged to the project's owner and organization.
 *
 * @property int $id
 * @property int|null $user_id The project's owner
 * @property int|null $organization_id
 * @property int|null $project_id
 * @property int|null $task_id A task's copy (TASK-003); null for the project's main sandbox
 * @property int|null $sandbox_id
 * @property string $provider
 * @property Carbon $started_at
 * @property Carbon $ended_at Estimated; in the future while it's still going
 */
#[Fillable(['user_id', 'organization_id', 'project_id', 'task_id', 'sandbox_id', 'provider', 'started_at', 'ended_at'])]
class SandboxSession extends Model
{
    /** @use HasFactory<SandboxSessionFactory> */
    use HasFactory;

    public $timestamps = false;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Work keeping a sandbox awake (SBX-014): an agent run or a platform job, from when it starts until it ends, or until
 * `expires_at` if it never says so (a crashed job).
 *
 * @property int $id
 * @property int $sandbox_id
 * @property string $reason
 * @property Carbon $expires_at
 */
#[Fillable(['reason', 'expires_at'])]
class SandboxHold extends Model
{
    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Sandbox, $this>
     */
    public function sandbox(): BelongsTo
    {
        return $this->belongsTo(Sandbox::class);
    }
}

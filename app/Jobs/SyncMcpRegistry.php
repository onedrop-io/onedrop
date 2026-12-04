<?php

namespace App\Jobs;

use App\Sandbox\Mcp\McpRegistry;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Bring OneDrop's copy of the MCP Registry up to date (AGT-021). A first copy reads some 55,000 servers, which takes
 * a few minutes.
 */
class SyncMcpRegistry implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 1800;

    public int $tries = 1;

    public int $uniqueFor = 1800;

    public function __construct(public bool $full = false) {}

    public function handle(McpRegistry $registry): void
    {
        $registry->sync($this->full);
    }
}

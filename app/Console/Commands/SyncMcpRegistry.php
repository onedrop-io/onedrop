<?php

namespace App\Console\Commands;

use App\Sandbox\Mcp\McpRegistry;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('mcp:sync-registry {--full : Read the whole registry, not only what changed}')]
#[Description('Update OneDrop\'s copy of the MCP Registry, which Settings → MCP servers searches (AGT-021)')]
class SyncMcpRegistry extends Command
{
    public function handle(McpRegistry $registry): int
    {
        $result = $registry->sync((bool) $this->option('full'));

        $this->info("Kept {$result['kept']} servers, removed {$result['removed']}.");

        return self::SUCCESS;
    }
}

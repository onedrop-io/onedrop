<?php

namespace App\Console\Commands;

use App\Sandbox\AwakeReconciler;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('sandbox:suspend-idle')]
#[Description('Freeze Docker sandboxes whose time awake is up (memory kept, woken by their next use), and stop ones frozen for longer (memory freed).')]
class SuspendIdleSandboxes extends Command
{
    /**
     * Docker sandboxes don't sleep by themselves: this applies their deadline when it passes (SBX-007). Managed
     * providers sleep by themselves (E2B at the deadline the app sets, Runtime and Blaxel when idle).
     */
    public function handle(AwakeReconciler $reconciler): int
    {
        ['asleep' => $asleep, 'stopped' => $stopped] = $reconciler->sweep('docker', (int) config('sandbox.providers.docker.stop_after_minutes'));

        if ($asleep + $stopped > 0) {
            $this->components->info("Froze {$asleep} sandbox(es), stopped {$stopped}.");
        }

        return self::SUCCESS;
    }
}

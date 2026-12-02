<?php

namespace App\Console\Commands;

use App\Sandbox\DeviceSweep;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('sandbox:sweep-computers')]
#[Description("Remove sandbox containers on people's computers that no project, task or move names any more, and hand the rest their sleep deadline again")]
class SweepComputerSandboxes extends Command
{
    /**
     * Removals that never reached a computer (its desktop app was closed) happen once it's connected (DESK-010).
     */
    public function handle(DeviceSweep $sweep): int
    {
        ['computers' => $computers, 'removed' => $removed] = $sweep->sweep();

        foreach ($removed as $id) {
            $this->components->twoColumnDetail($id, 'removed');
        }

        $this->components->info("Looked at {$computers} computer(s), removed ".count($removed).' container(s).');

        return self::SUCCESS;
    }
}

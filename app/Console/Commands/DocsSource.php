<?php

namespace App\Console\Commands;

use App\Marketing\SourceDocs;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Process;

#[Signature('docs:source {state? : on shows OneDrop\'s source and self-hosting in the docs, off hides them}')]
#[Description('Show or hide OneDrop\'s source and self-hosting in the docs (HOME-007)')]
class DocsSource extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $docs = SourceDocs::make();
        $state = $this->argument('state');

        if ($state === null) {
            $this->components->info('The docs '.($docs->exposed() ? 'show' : 'hide').' the source. Run docs:source on or off to change it.');

            return self::SUCCESS;
        }

        if (! in_array($state, ['on', 'off'], true)) {
            $this->components->error('Use on or off.');

            return self::FAILURE;
        }

        if ($problems = $docs->problems()) {
            foreach ($problems as $page => $found) {
                $this->components->error("{$page}: ".implode(' ', $found));
            }

            return self::FAILURE;
        }

        $changed = $docs->switch($state === 'on');

        // docs.json is rewritten whole, so put it back in the repo's own format.
        if (in_array('docs.json', $changed, true) && Process::path(base_path())->run(['npx', 'vp', 'fmt', 'docs/docs.json'])->failed()) {
            $this->components->warn('Run npx vp fmt docs/docs.json before committing.');
        }

        $this->components->info(($state === 'on' ? 'The docs now show the source.' : 'The docs now hide the source.').' Commit the changes to publish them.');
        $this->components->bulletList($changed);

        if ($state === 'on' && ! config('app.expose_source')) {
            $this->components->warn('The app still hides it here: set APP_EXPOSE_SOURCE=true in each install that should show it.');
        }

        return self::SUCCESS;
    }
}

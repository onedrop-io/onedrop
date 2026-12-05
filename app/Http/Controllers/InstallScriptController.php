<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;

class InstallScriptController extends Controller
{
    /** The scripts that install the `onedrop` command (WT-001), by the address people paste into a terminal. */
    protected const SCRIPTS = [
        'cli' => 'install.sh',
        'cli.ps1' => 'install.ps1',
    ];

    /**
     * `curl -fsSL https://onedrop.io/cli | sh` and `irm https://onedrop.io/cli.ps1 | iex` (WT-001). `/install` is
     * OneDrop's own installer (INSTALL-001).
     */
    public function __invoke(string $script): Response
    {
        $path = base_path('desktop/cli/dist/'.self::SCRIPTS[$script]);

        abort_unless(is_file($path), 404);

        return response((string) file_get_contents($path), 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Cache-Control' => 'public, max-age=300',
        ]);
    }
}

<?php

namespace App\Http\Controllers;

use App\Marketing\Recipes;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class InstallScriptController extends Controller
{
    /** The scripts that install the `onedrop` command (WT-001), by the address people paste into a terminal. */
    protected const SCRIPTS = [
        'cli' => 'install.sh',
        'cli.ps1' => 'install.ps1',
    ];

    /** The recipe whose video the `/cli` page shows (HOME-008, RECIPE-011). */
    protected const RECIPE = 'every-worktree-running';

    /**
     * `curl -fsSL https://onedrop.io/cli | sh` and `irm https://onedrop.io/cli.ps1 | iex` (WT-001). A browser asking
     * for HTML at `/cli` gets the page about the command instead (HOME-008); curl, wget and anything else get the
     * script. `/install` is OneDrop's own installer (INSTALL-001).
     */
    public function __invoke(Request $request, Recipes $recipes, string $script): Response
    {
        if ($script === 'cli' && $this->wantsPage($request)) {
            return $this->page($request, $recipes);
        }

        $path = base_path('desktop/cli/dist/'.self::SCRIPTS[$script]);

        abort_unless(is_file($path), 404);

        return response((string) file_get_contents($path), 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Cache-Control' => 'public, max-age=300',
        ]);
    }

    /**
     * A browser (or an Inertia visit) whose Accept header puts HTML ahead of anything else. curl and wget send
     * `*\/*`, which picks the script.
     */
    protected function wantsPage(Request $request): bool
    {
        return $request->header('X-Inertia') !== null
            || $request->prefers(['text/plain', 'text/html']) === 'text/html';
    }

    /**
     * The page: install the command, the steps, the recipe's video and its link preview (HOME-008).
     */
    protected function page(Request $request, Recipes $recipes): Response
    {
        $recipe = $recipes->find(self::RECIPE);

        $page = Inertia::render('cli', [
            'video' => $recipe?->video(),
            'poster' => $recipe?->poster(),
            'recipe' => $recipe?->slug,
        ])->withViewData(['meta' => array_filter([
            'title' => 'onedrop: every worktree, running at its own URL',
            'description' => 'Install the onedrop command and every git worktree gets its own copy of your whole app, at its own URL, in your computer’s Docker. No account needed.',
            'image' => $recipe?->card(),
            'image_alt' => 'Every worktree, running at its own URL',
        ])]);

        // `Vary: Accept` is added by VaryInstallScriptOnAccept, outside Inertia's middleware, which replaces it.
        return $page->toResponse($request);
    }
}

<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Sandbox\Drive\HomeSync;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The user's home folder in their current organization (DRIVE-005): what's in it, and deleting items from it.
 */
class HomeFolderController extends Controller
{
    public function __construct(protected HomeSync $home) {}

    /**
     * What's at the top of the home folder, with sizes.
     */
    public function index(Request $request): Response
    {
        $user = $request->user();
        $organization = $user->currentOrganization();

        return Inertia::render('settings/home-folder', [
            'organization' => $organization->name,
            'items' => $this->home->items($user, $organization),
        ]);
    }

    /**
     * Delete an item from the home folder; every sandbox removes it on its next sync.
     */
    public function destroy(Request $request, int $item): RedirectResponse
    {
        $user = $request->user();
        $organization = $user->currentOrganization();

        abort_unless($this->home->remove($user, $organization, $item), 404);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Deleted from your home folder.')]);

        return back();
    }
}

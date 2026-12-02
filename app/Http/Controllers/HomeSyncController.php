<?php

namespace App\Http\Controllers;

use App\Models\Sandbox;
use App\Sandbox\Drive\HomeSync;

/**
 * The same API as Drive's, for the Drive daemon that keeps a project's sandbox's home folder in step with its owner's
 * Home (DRIVE-005): one place, the home itself, limited to the top-level items the project gets.
 */
class HomeSyncController extends DriveSyncController
{
    protected function places(Sandbox $sandbox): array
    {
        $place = app(HomeSync::class)->placeFor($sandbox);

        return $place ? [$place] : [];
    }
}

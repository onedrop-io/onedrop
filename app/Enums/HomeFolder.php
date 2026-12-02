<?php

namespace App\Enums;

/**
 * What of its owner's home folder a project's sandboxes get (DRIVE-005): all of it, only the top-level items the owner
 * picked (`projects.home_items`), or none.
 */
enum HomeFolder: string
{
    case All = 'all';
    case Some = 'some';
    case None = 'none';
}

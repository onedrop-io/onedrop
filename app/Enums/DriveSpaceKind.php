<?php

namespace App\Enums;

/**
 * Where a Drive item lives (DRIVE-001): a person's own My Drive, the organization's shared drive, a group's, or a
 * person's home folder (DRIVE-005), which only their projects' sandboxes sync and Drive's pages never show.
 */
enum DriveSpaceKind: string
{
    case Personal = 'personal';
    case Organization = 'organization';
    case Group = 'group';
    case Home = 'home';
}

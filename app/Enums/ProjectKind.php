<?php

namespace App\Enums;

/**
 * What a project is: an app someone builds, a person's own computer (CMP-001), or a person's own Shell (DRIVE-006).
 * Nobody sees the last two in project lists.
 */
enum ProjectKind: string
{
    case App = 'app';
    case Computer = 'computer';
    case Shell = 'shell';
}

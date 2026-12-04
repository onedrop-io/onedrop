<?php

namespace App\Enums;

/**
 * Where a task's copy of the app starts (TASK-005).
 */
enum TaskStart: string
{
    /** A branch on the project's remote, at its newest commit, in a copy of Main: Main's dependencies, data and images, not its code or uncommitted changes. */
    case Branch = 'branch';

    /** A copy of Main's sandbox: its files, uncommitted changes, dependencies and data. */
    case Main = 'main';

    /** A copy of another task's copy, the same way. */
    case Task = 'task';
}

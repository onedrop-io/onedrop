<?php

namespace App\Sandbox;

/**
 * The computer a sandbox runs on (DESK-010) isn't connected: its desktop app is closed, or the computer is off or
 * asleep. Whatever was asked waits for it; removing a container is left to the hourly sweep (DeviceSweep).
 */
class DeviceOffline extends SandboxException {}

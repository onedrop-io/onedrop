<?php

namespace App\Enums;

/**
 * Whether a person's MCP server can be used by their agents (AGT-021).
 */
enum McpServerStatus: string
{
    case Connected = 'connected';
    /** It needs an OAuth sign-in: never done, or one OneDrop couldn't renew. */
    case NeedsSignIn = 'needs_sign_in';
    /** It couldn't be reached or set up; the server's error says why. */
    case Error = 'error';
}

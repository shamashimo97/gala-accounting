<?php

namespace App\Mcp;

use RuntimeException;

/** A refusal or problem the caller should read: returned as a tool error, never as a server error. */
class ToolError extends RuntimeException {}

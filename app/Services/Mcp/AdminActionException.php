<?php

namespace App\Services\Mcp;

use RuntimeException;

/**
 * An admin action was refused or failed. The message is written for Claude
 * (and through it, the staff member), so it never carries internals.
 */
class AdminActionException extends RuntimeException {}

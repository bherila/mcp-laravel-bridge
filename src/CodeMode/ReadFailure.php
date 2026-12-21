<?php

namespace Bherila\McpLaravelBridge\CodeMode;

use RuntimeException;

/** Only these fixed codes may cross the tool boundary. */
final class ReadFailure extends RuntimeException
{
    public function __construct(string $reason)
    {
        parent::__construct(in_array($reason, [
            'invalid_input', 'invalid_output', 'unknown_operation', 'read_failed',
            'runner_unavailable', 'script_failed', 'call_limit', 'time_limit', 'byte_limit',
        ], true) ? $reason : 'read_failed');
    }
}

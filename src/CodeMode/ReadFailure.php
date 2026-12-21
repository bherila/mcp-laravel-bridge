<?php

namespace Bherila\McpLaravelBridge\CodeMode;

use RuntimeException;

/**
 * A refusal the client may see. The code is one of a fixed set. The detail is also shown to the
 * client, so a dispatcher that throws this must state only what the caller may read, such as
 * "Not found." or a validation message. Any other exception reaches the client as `read_failed`.
 */
final class ReadFailure extends RuntimeException
{
    private const DETAIL_BYTES = 4096;

    public readonly ?string $detail;

    /** @param list<string> $logs Console output of the script that failed. */
    public function __construct(
        string $reason,
        ?string $detail = null,
        public readonly array $logs = [],
        public readonly bool $logsTruncated = false,
    ) {
        parent::__construct(in_array($reason, [
            'invalid_input', 'invalid_output', 'unknown_operation', 'read_failed', 'runner_unavailable',
            'script_failed', 'call_limit', 'time_limit', 'byte_limit', 'memory_limit',
        ], true) ? $reason : 'read_failed');
        // Cap the work before checking encoding. Ignore malformed bytes, including
        // a partial final character, without depending on the optional mbstring extension.
        $text = $detail === null || $detail === '' ? null : json_decode(
            json_encode(substr($detail, 0, self::DETAIL_BYTES), JSON_INVALID_UTF8_IGNORE | JSON_THROW_ON_ERROR),
            flags: JSON_THROW_ON_ERROR,
        );
        $this->detail = $text === '' ? null : $text;
    }

    /** @return array{error: string, detail?: string, logs?: list<string>, logs_truncated?: true} */
    public function toArray(): array
    {
        return ['error' => $this->getMessage()]
            + ($this->detail === null ? [] : ['detail' => $this->detail])
            + ($this->logs === [] ? [] : ['logs' => $this->logs])
            + ($this->logsTruncated ? ['logs_truncated' => true] : []);
    }
}

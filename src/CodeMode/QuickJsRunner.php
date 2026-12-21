<?php

namespace Bherila\McpLaravelBridge\CodeMode;

use InvalidArgumentException;
use JsonException;
use stdClass;
use Throwable;

/** A fresh, bounded QuickJS WebAssembly instance per invocation. No application runtime in the guest. */
final readonly class QuickJsRunner
{
    private const SCRIPT = __DIR__.'/../../runner/runner.mjs';

    public const CODE_BYTES = 32768;

    public function __construct(
        private string $node,
        private int $calls = 25,
        private int $wallMs = 10000,
        private int $cpuMs = 1000,
        private int $memoryMiB = 32,
        private int $bridgeBytes = 2097152,
        private int $outputBytes = 65536,
        private int $logBytes = 16384,
    ) {
        if (min($calls, $wallMs, $cpuMs, $bridgeBytes, $outputBytes, $logBytes) < 1 || $memoryMiB < 16 || $memoryMiB > 128) {
            throw new InvalidArgumentException('Use positive run limits and 16 to 128 MiB of guest memory.');
        }
    }

    public function available(): bool
    {
        return DIRECTORY_SEPARATOR === '/' && str_starts_with($this->node, '/') && is_file($this->node)
            && is_executable($this->node) && is_readable(self::SCRIPT) && function_exists('proc_open');
    }

    /** @return array{result: mixed, calls: int, logs?: list<string>, logs_truncated?: true} */
    public function run(string $code, ReadCatalog $catalog): array
    {
        if ($code === '' || strlen($code) > self::CODE_BYTES) {
            throw new ReadFailure('invalid_input');
        }
        if (! $this->available()) {
            throw new ReadFailure('runner_unavailable');
        }

        $deadline = hrtime(true) + $this->wallMs * 1_000_000;
        $script = realpath(self::SCRIPT);
        $process = RunnerProcess::start($this->node, [
            '--permission', '--allow-fs-read='.$script, '--disallow-code-generation-from-strings',
            '--max-old-space-size=64', '--disable-wasm-trap-handler', $script,
        ]);
        if ($process === null) {
            throw new ReadFailure('runner_unavailable');
        }

        try {
            $line = self::encode([
                'code' => $code, 'cpuMs' => $this->cpuMs,
                'memoryBytes' => $this->memoryMiB * 1048576, 'outputBytes' => $this->outputBytes,
                'logBytes' => $this->logBytes,
            ]);
            $count = $bytes = 0;
            while ($process->send($line, $deadline)) {
                $raw = $process->receive($deadline, max(65536, $this->outputBytes) * 2 + $this->logBytes + 8192);
                if ($raw === RunnerProcess::TIMED_OUT) {
                    throw new ReadFailure('time_limit');
                }
                if ($raw === RunnerProcess::TOO_LONG) {
                    throw new ReadFailure('byte_limit');
                }
                if ($raw === null) {
                    throw new ReadFailure('runner_unavailable');
                }
                $frame = json_decode($raw, false, 64, JSON_THROW_ON_ERROR);
                $logs = is_array($frame->logs ?? null) ? array_values(array_filter($frame->logs, is_string(...))) : [];
                $truncated = ($frame->logsTruncated ?? false) === true;
                if (($frame->type ?? null) === 'result' && is_string($frame->json ?? null)) {
                    if (strlen($frame->json) > $this->outputBytes) {
                        throw new ReadFailure('byte_limit');
                    }

                    return ['result' => json_decode($frame->json, false, 128, JSON_THROW_ON_ERROR), 'calls' => $count]
                        + ($logs === [] ? [] : ['logs' => $logs])
                        + ($truncated ? ['logs_truncated' => true] : []);
                }
                if (($frame->type ?? null) !== 'read' || ! is_string($frame->request ?? null)) {
                    $reason = $frame->error ?? null;
                    throw new ReadFailure(
                        in_array($reason, ['byte_limit', 'time_limit', 'memory_limit'], true) ? $reason : 'script_failed',
                        is_string($frame->detail ?? null) ? $frame->detail : null,
                        $logs,
                        $truncated,
                    );
                }
                if (++$count > $this->calls) {
                    throw new ReadFailure('call_limit');
                }
                $bytes += strlen($frame->request);
                if ($bytes > $this->bridgeBytes) {
                    throw new ReadFailure('byte_limit');
                }
                $call = json_decode($frame->request, false, 128, JSON_THROW_ON_ERROR);
                try {
                    if (! is_string($call->name ?? null) || ! (($call->input ?? null) instanceof stdClass)) {
                        throw new ReadFailure('invalid_input');
                    }
                    $line = self::encode(['data' => $catalog->call($call->name, $call->input)]);
                } catch (ReadFailure $failure) {
                    $line = self::encode($failure->toArray());
                } catch (Throwable) {
                    $line = self::encode(['error' => 'read_failed']);
                }
                $bytes += strlen($line);
                if ($bytes > $this->bridgeBytes) {
                    throw new ReadFailure('byte_limit');
                }
            }

            throw new ReadFailure(hrtime(true) >= $deadline ? 'time_limit' : 'runner_unavailable');
        } catch (JsonException) {
            throw new ReadFailure('script_failed');
        } finally {
            $process->close();
        }
    }

    private static function encode(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }
}

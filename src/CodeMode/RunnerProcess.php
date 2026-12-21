<?php

namespace Bherila\McpLaravelBridge\CodeMode;

/**
 * One runner process and its two pipes: started with an empty environment in a fresh empty
 * directory, read and written line by line against a deadline, and always ended (SIGTERM, then
 * SIGKILL) and reaped on close. Its stderr goes nowhere.
 */
final class RunnerProcess
{
    /** {@see receive()} found no line before the deadline. */
    public const string TIMED_OUT = "\0timed-out";

    /** {@see receive()} found a line longer than allowed. */
    public const string TOO_LONG = "\0too-long";

    /** How long a process has to end after SIGTERM before it gets SIGKILL. */
    private const int TERM_GRACE_NS = 200_000_000;

    private string $buffer = '';

    /**
     * @param  resource  $process
     * @param  resource  $stdin
     * @param  resource  $stdout
     */
    private function __construct(
        private $process,
        private $stdin,
        private $stdout,
        private readonly string $directory,
    ) {}

    /** @param  list<string>  $arguments */
    public static function start(string $binary, array $arguments): ?self
    {
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'code-mode-'.bin2hex(random_bytes(8));
        if (! @mkdir($directory, 0700)) {
            return null;
        }

        $process = @proc_open(
            [$binary, ...$arguments],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            $directory,
            [],
        );
        if (! is_resource($process)) {
            @rmdir($directory);

            return null;
        }

        stream_set_blocking($pipes[0], false);
        stream_set_blocking($pipes[1], false);

        return new self($process, $pipes[0], $pipes[1], $directory);
    }

    /** Write one line. False when the process is gone or the deadline (hrtime ns) passed first. */
    public function send(string $line, int $deadline): bool
    {
        $pending = $line."\n";
        while ($pending !== '') {
            $remaining = $deadline - hrtime(true);
            if ($remaining <= 0) {
                return false;
            }
            $read = null;
            $write = [$this->stdin];
            $except = null;
            $ready = @stream_select($read, $write, $except, intdiv($remaining, 1_000_000_000), intdiv($remaining % 1_000_000_000, 1_000));
            if ($ready === false) {
                return false;
            }
            if ($ready === 0) {
                continue;
            }
            $written = @fwrite($this->stdin, $pending);
            if ($written === false || ($written === 0 && feof($this->stdin))) {
                return false;
            }
            $pending = (string) substr($pending, $written);
        }

        return true;
    }

    /**
     * Read one line without its newline: the line, null when the process closed its output first,
     * {@see TIMED_OUT} or {@see TOO_LONG}.
     */
    public function receive(int $deadline, int $maxBytes): ?string
    {
        while (true) {
            $newline = strpos($this->buffer, "\n");
            if ($newline !== false) {
                $line = substr($this->buffer, 0, $newline);
                $this->buffer = (string) substr($this->buffer, $newline + 1);

                return strlen($line) > $maxBytes ? self::TOO_LONG : $line;
            }
            if (strlen($this->buffer) > $maxBytes) {
                return self::TOO_LONG;
            }

            $remaining = $deadline - hrtime(true);
            if ($remaining <= 0) {
                return self::TIMED_OUT;
            }
            $read = [$this->stdout];
            $write = null;
            $except = null;
            $ready = @stream_select($read, $write, $except, intdiv($remaining, 1_000_000_000), intdiv($remaining % 1_000_000_000, 1_000));
            if ($ready === false) {
                return null;
            }
            if ($ready === 0) {
                continue;
            }
            $chunk = @fread($this->stdout, 65_536);
            if ($chunk === false || ($chunk === '' && feof($this->stdout))) {
                return null;
            }
            $this->buffer .= $chunk;
        }
    }

    /** Kill the process if it still runs, reap it, and remove its directory. */
    public function close(): void
    {
        if (is_resource($this->stdin)) {
            fclose($this->stdin);
        }
        if (is_resource($this->stdout)) {
            fclose($this->stdout);
        }
        if (is_resource($this->process)) {
            if ($this->running()) {
                proc_terminate($this->process, 15);
                $until = hrtime(true) + self::TERM_GRACE_NS;
                while ($this->running() && hrtime(true) < $until) {
                    usleep(2_000);
                }
                if ($this->running()) {
                    proc_terminate($this->process, 9);
                }
            }
            proc_close($this->process);
        }
        @rmdir($this->directory);
    }

    /**
     * Whether the process still runs, asked afresh each time: it can end at any moment.
     *
     * @phpstan-impure
     */
    private function running(): bool
    {
        return proc_get_status($this->process)['running'];
    }
}

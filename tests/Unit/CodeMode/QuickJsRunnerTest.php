<?php

namespace Bherila\McpLaravelBridge\Tests\Unit\CodeMode;

use Bherila\McpLaravelBridge\Capabilities\AvailabilityReport;
use Bherila\McpLaravelBridge\Capabilities\Effect;
use Bherila\McpLaravelBridge\Capabilities\McpBinding;
use Bherila\McpLaravelBridge\Capabilities\Operation;
use Bherila\McpLaravelBridge\Capabilities\Requirement;
use Bherila\McpLaravelBridge\CodeMode\QuickJsRunner;
use Bherila\McpLaravelBridge\CodeMode\ReadCatalog;
use Bherila\McpLaravelBridge\CodeMode\ReadFailure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

final class QuickJsRunnerTest extends TestCase
{
    private int $calls = 0;

    private function catalog(): ReadCatalog
    {
        $read = new Operation('list', 'List', 'List items', Effect::Read, Requirement::authenticated(), mcp: new McpBinding('list_items'));
        $write = $read->with(id: 'remove', effect: Effect::Destructive, mcp: new McpBinding('remove'));

        return new ReadCatalog(fn () => new AvailabilityReport([$read, $write], []), function () {
            if (++$this->calls > 2) {
                throw new RuntimeException('private diagnostic');
            }

            return ['label' => 'Synthetic', 'count' => 3, 'empty' => new stdClass];
        }, ['list', 'remove']);
    }

    private function runner(int ...$limits): QuickJsRunner
    {
        $node = getenv('BRIDGE_TEST_NODE');
        if (! $node) {
            self::markTestSkipped('Set BRIDGE_TEST_NODE to the absolute path of Node.js to test the runner.');
        }
        $runner = new QuickJsRunner($node, ...$limits);
        self::assertTrue($runner->available());

        return $runner;
    }

    public function test_only_the_computed_answer_returns_and_objects_keep_their_shape(): void
    {
        $result = $this->runner()->run(<<<'JS'
            async () => {
              const a = await api.call('list_items')
              const b = api.call('list_items')
              return { total: a.count + b.count, detail: a.empty, map: {0: 'x'}, list: [] }
            }
            JS, $this->catalog());
        self::assertSame('{"result":{"total":6,"detail":{},"map":{"0":"x"},"list":[]},"calls":2}', json_encode($result));
        self::assertSame(2, $this->calls);
    }

    public function test_no_hidden_calls_or_host_diagnostics_reach_the_program(): void
    {
        $result = $this->runner()->run(<<<'JS'
            () => ['remove','unknown','list_items','list_items','list_items'].map(name => {
              try { return api.call(name).count } catch (error) { return error.message }
            })
            JS, $this->catalog());
        self::assertSame(['unknown_operation', 'unknown_operation', 3, 3, 'read_failed'], $result['result']);
        self::assertSame(3, $this->calls);
    }

    public function test_each_program_has_a_fresh_guest(): void
    {
        $runner = $this->runner();
        $runner->run('() => { globalThis.previous = 42; return true }', $this->catalog());
        $result = $runner->run('() => [typeof previous, typeof process, typeof require, typeof fetch]', $this->catalog());
        self::assertSame(array_fill(0, 4, 'undefined'), $result['result']);
    }

    public static function limits(): iterable
    {
        yield 'malformed calls spend the budget' => [['calls' => 1], '() => { try { api.call("list_items", []) } catch {} return api.call("list_items") }', 'call_limit'];
        yield 'output' => [['outputBytes' => 5], '() => "abcdef"', 'byte_limit'];
        yield 'bridge' => [['bridgeBytes' => 5], '() => api.call("list_items")', 'byte_limit'];
        yield 'wall' => [['wallMs' => 1], '() => { while (true) {} }', 'time_limit'];
        yield 'cpu' => [['cpuMs' => 20], '() => { while (true) {} }', 'time_limit'];
        yield 'memory' => [['memoryMiB' => 16], '() => { const all = []; for (;;) all.push(new Array(100000).fill(1)) }', 'memory_limit'];
        yield 'no result' => [[], '() => undefined', 'script_failed'];
    }

    public static function mistakes(): iterable
    {
        yield 'type error' => ["() => {\n  return undefined.name\n}", "TypeError: cannot read property 'name' of undefined (line 2)"];
        yield 'syntax error' => ['() => (', '(line 2)'];
        yield 'unknown method' => ['() => api.list_items()', 'TypeError: not a function'];
        yield 'thrown value' => ['() => { throw "plain" }', 'plain'];
        yield 'unpaired surrogate' => ['() => { throw new Error("\ud83d") }', 'Error: '];
        yield 'never settles' => ['() => new Promise(() => {})', 'never settles'];
        yield 'no result' => ['() => {}', 'Return a JSON value.'];
        yield 'uncaught refusal' => ['() => api.call("missing")', 'Error: unknown_operation'];
    }

    #[DataProvider('mistakes')]
    public function test_a_failed_script_says_what_to_fix(string $code, string $detail): void
    {
        try {
            $this->runner()->run($code, $this->catalog());
            self::fail('Expected refusal.');
        } catch (ReadFailure $failure) {
            self::assertSame('script_failed', $failure->getMessage());
            self::assertStringContainsString($detail, (string) $failure->detail);
        }
    }

    public function test_guest_text_is_bounded(): void
    {
        try {
            $this->runner()->run('() => { throw new Error("x".repeat(100000)) }', $this->catalog());
            self::fail('Expected refusal.');
        } catch (ReadFailure $failure) {
            self::assertLessThan(1100, strlen((string) $failure->detail));
        }
        $result = $this->runner(logBytes: 40)->run('() => { for (let i = 0; i < 1000; i++) console.log(); return 1 }', $this->catalog());
        self::assertCount(10, $result['logs']);
        self::assertTrue($result['logs_truncated']);
    }

    public function test_console_output_returns_with_a_result_and_with_a_failure(): void
    {
        $result = $this->runner()->run('() => { console.log("seen", {a: 1}); return 1 }', $this->catalog());
        self::assertSame(['result' => 1, 'calls' => 0, 'logs' => ['seen {"a":1}']], $result);
        try {
            $this->runner()->run('() => { console.log("before"); throw new Error("stop") }', $this->catalog());
            self::fail('Expected refusal.');
        } catch (ReadFailure $failure) {
            self::assertSame(['before'], $failure->logs);
        }
    }

    public function test_only_a_dispatcher_that_explains_a_refusal_reaches_the_script(): void
    {
        $read = new Operation('get', 'Get', 'Get an item', Effect::Read, Requirement::authenticated(), mcp: new McpBinding('get'));
        $script = '() => { try { api.call("get") } catch (error) { return error.message } }';
        $answer = function (\Throwable $thrown) use ($read, $script): string {
            $catalog = new ReadCatalog(fn () => new AvailabilityReport([$read], []), fn () => throw $thrown, ['get']);

            return $this->runner()->run($script, $catalog)['result'];
        };
        self::assertSame('read_failed: Not found.', $answer(new ReadFailure('read_failed', 'Not found.')));
        self::assertSame('read_failed', $answer(new RuntimeException('private diagnostic')));
    }

    #[DataProvider('limits')]
    public function test_bounds_are_enforced(array $limits, string $code, string $reason): void
    {
        $runner = $this->runner(...$limits);
        try {
            $runner->run($code, $this->catalog());
            self::fail('Expected refusal.');
        } catch (ReadFailure $failure) {
            self::assertSame($reason, $failure->getMessage());
            self::assertSame(0, $this->calls);
        }
    }
}

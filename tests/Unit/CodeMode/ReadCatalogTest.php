<?php

namespace Bherila\McpLaravelBridge\Tests\Unit\CodeMode;

use Bherila\McpLaravelBridge\Capabilities\AvailabilityReport;
use Bherila\McpLaravelBridge\Capabilities\Effect;
use Bherila\McpLaravelBridge\Capabilities\McpBinding;
use Bherila\McpLaravelBridge\Capabilities\McpKind;
use Bherila\McpLaravelBridge\Capabilities\Operation;
use Bherila\McpLaravelBridge\Capabilities\Requirement;
use Bherila\McpLaravelBridge\CodeMode\ReadCatalog;
use Bherila\McpLaravelBridge\CodeMode\ReadFailure;
use LogicException;
use PHPUnit\Framework\TestCase;
use stdClass;

final class ReadCatalogTest extends TestCase
{
    private static function op(string $name, Effect $effect = Effect::Read): Operation
    {
        return new Operation('items.'.$name, 'Items', 'Synthetic inventory', $effect, Requirement::authenticated(), mcp: new McpBinding($name));
    }

    public function test_selects_only_regular_reads_and_keeps_direct_choices(): void
    {
        $all = array_map(fn (Effect $effect) => self::op($effect->value, $effect), Effect::cases());
        $all[] = self::op('pinned');
        $all[] = self::op('only_direct');
        $all[] = self::op('prompt')->with(mcp: new McpBinding(kind: McpKind::Prompt));
        $all[] = self::op('rest')->with(mcp: null);
        $report = new AvailabilityReport($all, []);
        $catalog = new ReadCatalog(fn () => $report, fn (Operation $operation) => $operation->id,
            array_diff($report->availableIds(), ['items.only_direct']), ['items.pinned']);

        self::assertSame(['local_write', 'external_write', 'destructive', 'upload', 'download', 'pinned', 'only_direct'],
            array_map(fn ($op) => $op->mcpName(), $catalog->direct));
        self::assertSame(['read', 'pinned'], array_column($catalog->search()['operations'], 'name'));
        self::assertSame('items.read', $catalog->call('read', new stdClass));
        foreach (['items.read', 'only_direct', 'local_write', 'external_write', 'destructive', 'upload', 'download', 'prompt', 'rest'] as $name) {
            try {
                $catalog->call($name, new stdClass);
                self::fail($name);
            } catch (ReadFailure $failure) {
                self::assertSame('unknown_operation', $failure->getMessage());
            }
        }
    }

    public function test_dispatch_rechecks_availability_and_input_even_after_discovery(): void
    {
        $operation = self::op('get')->with(input: ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'integer']]]);
        $report = new AvailabilityReport([$operation], []);
        $calls = 0;
        $catalog = new ReadCatalog(function () use (&$report) { return $report; },
            function ($op, $input) use (&$calls) { ++$calls; return $input; }, ['items.get']);
        self::assertSame(['id'], $catalog->search(name: 'get')['operations'][0]['inputSchema']['required']);
        try {
            $catalog->call('get', (object) ['id' => '1']);
            self::fail();
        } catch (ReadFailure $failure) {
            self::assertSame('invalid_input', $failure->getMessage());
            self::assertStringContainsString('/id', (string) $failure->detail);
        }
        self::assertSame(4, $catalog->call('get', (object) ['id' => 4])->id);
        $report = new AvailabilityReport([], []);
        self::assertSame([], $catalog->search()['operations']);
        try {
            $catalog->call('get', (object) ['id' => 4]);
            self::fail();
        } catch (ReadFailure $failure) {
            self::assertSame('unknown_operation', $failure->getMessage());
        }
        self::assertSame(1, $calls);
    }

    public function test_search_pages_the_visible_set_and_loads_schemas_only_by_name(): void
    {
        $report = new AvailabilityReport(array_map(fn ($n) => self::op('item_'.$n), range(1, 26)), []);
        $catalog = new ReadCatalog(fn () => $report, fn () => null, $report->availableIds());
        $first = $catalog->search('INVENTORY');
        self::assertCount(25, $first['operations']);
        self::assertCount(25, $catalog->search('inventory  item')['operations'], 'Words match in any order.');
        self::assertSame([], $catalog->search('inventory missing')['operations']);
        self::assertArrayNotHasKey('inputSchema', $first['operations'][0]);
        self::assertSame(25, $first['next_offset']);
        self::assertSame(['operations' => [['name' => 'item_26', 'title' => 'Items']], 'next_offset' => null], $catalog->search(offset: 25));
    }

    public function test_an_alias_cannot_shadow_a_helper(): void
    {
        $op = self::op('get')->with(mcp: new McpBinding('get', legacyAliases: ['execute_code']));
        $this->expectException(LogicException::class);
        new ReadCatalog(fn () => new AvailabilityReport([$op], []), fn () => null, ['items.get']);
    }

    public function test_failure_detail_is_valid_utf8_within_the_byte_budget(): void
    {
        $prefix = str_repeat('x', 4095);
        self::assertSame($prefix, (new ReadFailure('read_failed', $prefix.'é'))->detail);
        self::assertSame('valid', (new ReadFailure('read_failed', "valid\xff"))->detail);
        self::assertSame(['error' => 'read_failed'], (new ReadFailure('read_failed', "\xff"))->toArray());
    }

    public function test_output_contract_applies_to_nested_calls(): void
    {
        $op = self::op('get')->with(output: ['type' => 'object', 'required' => ['id']]);
        $catalog = new ReadCatalog(fn () => new AvailabilityReport([$op], []), fn () => [], ['items.get']);
        $this->expectExceptionMessage('invalid_output');
        $catalog->call('get', new stdClass);
    }
}

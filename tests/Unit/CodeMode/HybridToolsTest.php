<?php

namespace Bherila\McpLaravelBridge\Tests\Unit\CodeMode;

use Bherila\McpLaravelBridge\Capabilities\AvailabilityReport;
use Bherila\McpLaravelBridge\Capabilities\Effect;
use Bherila\McpLaravelBridge\Capabilities\McpBinding;
use Bherila\McpLaravelBridge\Capabilities\Operation;
use Bherila\McpLaravelBridge\Capabilities\OperationToolFactory;
use Bherila\McpLaravelBridge\Capabilities\Requirement;
use Bherila\McpLaravelBridge\CodeMode\HybridTools;
use Bherila\McpLaravelBridge\CodeMode\QuickJsRunner;
use Bherila\McpLaravelBridge\CodeMode\ReadCatalog;
use Bherila\McpLaravelBridge\Mcp\LocalOnlySchemaValidator;
use Bherila\McpLaravelBridge\Mcp\ValidatedCallToolHandler;
use Mcp\Schema\JsonRpc\Response;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Server\Capability\Registry;
use Mcp\Server\Capability\Registry\ReferenceHandler;
use Mcp\Server\Handler\Request\CallToolHandler;
use Mcp\Server\Session\SessionInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class HybridToolsTest extends TestCase
{
    private function registry(?QuickJsRunner $runner = null, array $selected = ['get'], int $bytes = 4096): Registry
    {
        $read = new Operation('get', 'Get', 'Get an item', Effect::Read, Requirement::authenticated(),
            mcp: new McpBinding('item_get'), input: ['properties' => ['id' => ['type' => 'integer']], 'required' => ['id']]);
        $write = $read->with(id: 'save', mcp: new McpBinding('item_save'), effect: Effect::LocalWrite);
        $catalog = new ReadCatalog(fn () => new AvailabilityReport([$read, $write], []),
            fn ($op, $input) => ['id' => $input->id, 'label' => str_repeat('x', 180)], $selected);
        $registry = new Registry;
        foreach ($catalog->direct as $operation) {
            $registry->registerTool((new OperationToolFactory)->tool($operation), fn (int $id) => ['id' => $id]);
        }
        (new HybridTools($catalog, [['type' => 'oauth2', 'scopes' => ['mcp:use']]], $runner, $bytes))->register($registry);

        return $registry;
    }

    private function call(Registry $registry, string $name, array $args): CallToolResult
    {
        $handler = new ValidatedCallToolHandler(
            new CallToolHandler($registry, new ReferenceHandler, new NullLogger),
            $registry, new LocalOnlySchemaValidator, [], new NullLogger,
        );
        $request = (new CallToolRequest($name, $args))->withId(1);
        $response = $handler->handle($request, $this->createStub(SessionInterface::class));
        self::assertInstanceOf(Response::class, $response, json_encode($response));
        self::assertInstanceOf(CallToolResult::class, $response->result);

        return $response->result;
    }

    public function test_no_selected_reads_changes_nothing(): void
    {
        self::assertSame(['item_get', 'item_save'], array_keys($this->registry(selected: [])->getTools()->references));
    }

    public function test_no_runner_keeps_discovery_single_reads_and_individual_write_tools(): void
    {
        $registry = $this->registry(new QuickJsRunner('/unavailable/node'));
        self::assertSame(['item_save', 'search_operations', 'call_operation'], array_keys($registry->getTools()->references));
        self::assertFalse($registry->getTool('item_save')->tool->annotations->readOnlyHint);
        self::assertTrue($registry->getTool('call_operation')->tool->annotations->readOnlyHint);
        self::assertSame('item_get', $this->call($registry, 'search_operations', [])->structuredContent['operations'][0]['name']);
        self::assertSame(5, $this->call($registry, 'call_operation', ['name' => 'item_get', 'input' => (object) ['id' => 5]])->structuredContent['result']->id);
        self::assertSame('invalid_input', $this->call($registry, 'call_operation', ['name' => 'item_get'])->structuredContent['error']);
        self::assertSame('unknown_operation', $this->call($registry, 'call_operation', ['name' => 'item_save'])->structuredContent['error']);
    }

    public function test_exact_discovery_returns_the_selected_schema_through_the_output_validator(): void
    {
        $result = $this->call($this->registry(), 'search_operations', ['name' => 'item_get']);
        $row = $result->structuredContent['operations'][0];
        self::assertSame('integer', $row['inputSchema']['properties']['id']['type']);
        self::assertNull($row['outputSchema']);
        self::assertNull($result->structuredContent['next_offset']);
    }

    public function test_result_limit_accounts_for_both_copies(): void
    {
        $result = $this->call($this->registry(bytes: 350), 'call_operation', ['name' => 'item_get', 'input' => (object) ['id' => 3]]);
        self::assertTrue($result->isError);
        self::assertSame(['error' => 'byte_limit'], $result->structuredContent);
    }

    public function test_a_detail_is_dropped_before_it_breaks_the_reply_limit(): void
    {
        $refused = fn (int $bytes) => $this->call($this->registry(bytes: $bytes), 'call_operation', ['name' => 'item_get', 'input' => (object) ['id' => 'x']]);
        self::assertStringContainsString('/id', $refused(4096)->structuredContent['detail']);
        self::assertSame(['error' => 'invalid_input'], $refused(256)->structuredContent);
    }

    public function test_the_sdk_can_chain_reads_while_a_write_stays_direct(): void
    {
        $node = getenv('BRIDGE_TEST_NODE');
        if (! $node) {
            self::markTestSkipped('Set BRIDGE_TEST_NODE to run the SDK integration.');
        }
        $registry = $this->registry(new QuickJsRunner($node));
        $logged = $this->call($registry, 'execute_code', ['code' => '() => { console.log("ok"); return null }']);
        self::assertSame(['result' => null, 'calls' => 0, 'logs' => ['ok']], $logged->structuredContent);
        $result = $this->call($registry, 'execute_code', ['code' => <<<'JS'
            () => {
                const item = api.call("item_get", {id: 5})
                try { api.call("item_save", {id: item.id}) } catch (e) { return [item.id, e.message] }
            }
            JS]);
        self::assertFalse($result->isError);
        self::assertSame(['result' => [5, 'unknown_operation'], 'calls' => 2], $result->structuredContent);
    }
}

<?php

namespace Bherila\McpLaravelBridge\Tests\Feature;

use Bherila\McpLaravelBridge\Http\StreamableHttpResponder;
use Bherila\McpLaravelBridge\Mcp\LocalOnlySchemaValidator;
use Bherila\McpLaravelBridge\Mcp\OriginalShapeSchemaValidator;
use Bherila\McpLaravelBridge\Mcp\RequestArguments;
use Illuminate\Http\Request;
use Mcp\Schema\ServerCapabilities;
use Mcp\Schema\Tool;
use Mcp\Server\Capability\Discovery\SchemaValidator;
use Mcp\Server\Capability\Registry;
use Mcp\Server\Server;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;

/**
 * SDK 0.10 validates tool input in its JSON shape, which is why OriginalShapeSchemaValidator
 * no longer substitutes the wire arguments. Pin that, through the bridge's validators.
 */
final class ToolArgumentShapeTest extends TestCase
{
    /** @return iterable<string, array{callable(string): SchemaValidator}> */
    public static function validatorProvider(): iterable
    {
        yield 'local-only' => [static fn (string $body): SchemaValidator => new LocalOnlySchemaValidator(new NullLogger)];
        yield 'original-shape (deprecated)' => [static fn (string $body): SchemaValidator => new OriginalShapeSchemaValidator(
            new NullLogger,
            new RequestArguments(Request::create('/mcp', 'POST', content: $body)),
        )];
    }

    /** @param callable(string): SchemaValidator $validator */
    #[DataProvider('validatorProvider')]
    public function test_object_and_list_arguments_stay_distinct(callable $validator): void
    {
        $accepted = $this->callTool(['metadata' => (object) [], 'tags' => []], $validator);
        self::assertArrayHasKey('result', $accepted, json_encode($accepted, JSON_THROW_ON_ERROR));
        self::assertSame(['ok' => true], $accepted['result']['structuredContent']);

        foreach ([['metadata' => [], 'tags' => []], ['metadata' => (object) [], 'tags' => (object) []]] as $arguments) {
            $refused = $this->callTool($arguments, $validator);
            self::assertSame(-32602, $refused['error']['code'] ?? null, json_encode($refused, JSON_THROW_ON_ERROR));
        }
    }

    /**
     * @param array<string, mixed> $arguments
     * @param callable(string): SchemaValidator $validator
     * @return array<string, mixed>
     */
    private function callTool(array $arguments, callable $validator): array
    {
        $body = json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => 'things.tag', 'arguments' => $arguments],
        ], JSON_THROW_ON_ERROR);
        $registry = new Registry;
        $registry->registerTool(new Tool(
            name: 'things.tag',
            title: 'Tag a thing',
            inputSchema: [
                'type' => 'object',
                'properties' => ['metadata' => ['type' => 'object'], 'tags' => ['type' => 'array']],
                'required' => ['metadata', 'tags'],
                'additionalProperties' => false,
            ],
            description: null,
            annotations: null,
            outputSchema: ['type' => 'object', 'properties' => ['ok' => ['type' => 'boolean']], 'required' => ['ok']],
        ), static fn (): array => ['ok' => true]);
        $server = Server::builder()
            ->setServerInfo('Bridge shape test', '1.0.0')
            ->setRegistry($registry)
            ->setCapabilities(new ServerCapabilities(tools: true))
            ->setSchemaValidator($validator($body))
            ->build();
        $request = Request::create('/mcp', 'POST', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
            'HTTP_MCP_PROTOCOL_VERSION' => '2025-11-25',
        ], content: $body);

        $response = (new StreamableHttpResponder)->run($request, $server, null, 65_536);

        return json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}

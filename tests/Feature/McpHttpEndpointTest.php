<?php

namespace Bherila\McpLaravelBridge\Tests\Feature;

use Bherila\McpLaravelBridge\Http\McpHttpEndpoint;
use Bherila\McpLaravelBridge\Http\McpHttpPolicy;
use Bherila\McpLaravelBridge\Http\PrevalidatedRequestMiddleware;
use Bherila\McpLaravelBridge\Http\SdkMiddlewareProfile;
use Bherila\McpLaravelBridge\Http\StreamableHttpResponder;
use Bherila\McpLaravelBridge\Testing\McpHttpConformanceAssertions;
use Bherila\McpLaravelBridge\Testing\SyntheticMcpServerFactory;
use Illuminate\Http\Request;
use Mcp\Server\Server;
use Mcp\Server\Session\InMemorySessionStore;
use Mcp\Server\Transport\Http\Middleware\ProtocolVersionMiddleware;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class McpHttpEndpointTest extends TestCase
{
    use McpHttpConformanceAssertions;

    #[DataProvider('handshakeProtocolProvider')]
    public function test_hardened_endpoint_initializes_and_lists_tools_through_the_official_sdk(string $protocol): void
    {
        $endpoint = new McpHttpEndpoint(new StreamableHttpResponder);
        $policy = new McpHttpPolicy(['https://client.example'], ['mcp.example']);
        $server = SyntheticMcpServerFactory::make();

        $initialization = $endpoint->run(
            $this->request([
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'initialize',
                'params' => [
                    'protocolVersion' => $protocol,
                    'capabilities' => [],
                    'clientInfo' => ['name' => 'consumer-test', 'version' => '1.0.0'],
                ],
            ], protocol: $protocol),
            $server,
            $policy,
        );

        self::assertSame(200, $initialization->getStatusCode());
        self::assertPrivateMcpResponse($initialization);
        self::assertAllowedMcpOrigin($initialization, 'https://client.example');
        // Without Builder::setSession(), SDK 0.10 serves handshake-era clients without a session.
        self::assertNull($initialization->headers->get('Mcp-Session-Id'));
        $session = null;

        $tools = $endpoint->run(
            $this->request(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list', 'params' => []], $session, $protocol),
            $server,
            $policy,
        );
        self::assertSame(200, $tools->getStatusCode());
        $payload = json_decode((string) $tools->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('bridge.ping', $payload['result']['tools'][0]['name']);

        $called = $endpoint->run(
            $this->request([
                'jsonrpc' => '2.0',
                'id' => 3,
                'method' => 'tools/call',
                'params' => ['name' => 'bridge.ping', 'arguments' => (object) []],
            ], $session, $protocol),
            $server,
            $policy,
        );
        self::assertSame(200, $called->getStatusCode());
        $callPayload = json_decode((string) $called->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('result', $callPayload, json_encode($callPayload, JSON_THROW_ON_ERROR));
        self::assertTrue($callPayload['result']['structuredContent']['ok']);

        $unsupported = $endpoint->run(
            $this->request(['jsonrpc' => '2.0', 'id' => 4, 'method' => 'resources/list', 'params' => []], $session, $protocol),
            $server,
            $policy,
        );
        $unsupportedPayload = json_decode((string) $unsupported->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue(
            array_key_exists('error', $unsupportedPayload)
            || isset($unsupportedPayload['result']['resources']),
            'Unsupported capabilities must produce a bounded protocol result or error.',
        );
    }

    /** @return iterable<string, array{string}> */
    public static function handshakeProtocolProvider(): iterable
    {
        yield '2025-06-18 consumer' => ['2025-06-18'];
        yield '2025-11-25 consumer' => ['2025-11-25'];
    }

    public function test_sdk_profile_does_not_put_handshake_protocol_middleware_at_the_modern_edge(): void
    {
        $profile = SdkMiddlewareProfile::forHardenedLaravelEdge();

        self::assertCount(1, $profile);
        self::assertInstanceOf(PrevalidatedRequestMiddleware::class, $profile[0]);
        self::assertNotInstanceOf(ProtocolVersionMiddleware::class, $profile[0]);
    }

    public function test_a_session_serves_only_the_principal_that_opened_it(): void
    {
        $endpoint = new McpHttpEndpoint(new StreamableHttpResponder);
        $policy = new McpHttpPolicy(['https://client.example'], ['mcp.example']);
        $server = SyntheticMcpServerFactory::make(sessions: new InMemorySessionStore);

        $initialization = $endpoint->run($this->initialize(), $server, $policy, 'principal-a');
        self::assertSame(200, $initialization->getStatusCode());
        $session = $initialization->headers->get('Mcp-Session-Id');
        self::assertIsString($session);
        $list = ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list', 'params' => []];

        $owner = $endpoint->run($this->request($list, $session), $server, $policy, static fn (Request $request): string => 'principal-a');
        self::assertSame(200, $owner->getStatusCode());
        self::assertSame('bridge.ping', json_decode((string) $owner->getContent(), true, flags: JSON_THROW_ON_ERROR)['result']['tools'][0]['name']);

        foreach (['principal-b', null] as $other) {
            $refused = $endpoint->run($this->request($list, $session), $server, $policy, $other);
            self::assertSame(404, $refused->getStatusCode(), 'A session must not serve another principal.');
            self::assertPrivateMcpResponse($refused);
            self::assertStringNotContainsString('bridge.ping', (string) $refused->getContent());
        }
    }

    public function test_an_empty_principal_is_refused_before_dispatch(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new StreamableHttpResponder)->run($this->initialize(), SyntheticMcpServerFactory::make(), null, 65_536, '');
    }

    #[DataProvider('batchBodyProvider')]
    public function test_a_json_rpc_batch_is_refused_at_the_edge_before_the_server_is_constructed(string $body): void
    {
        $constructed = false;
        $called = false;
        $request = $this->request([]);
        $request = Request::create('/mcp', 'POST', server: $request->server->all(), content: $body);

        $response = (new McpHttpEndpoint(new StreamableHttpResponder))->run(
            $request,
            static function () use (&$constructed, &$called): Server {
                $constructed = true;

                return SyntheticMcpServerFactory::make(static function () use (&$called): array {
                    $called = true;

                    return ['ok' => true];
                });
            },
            new McpHttpPolicy(['https://client.example'], ['mcp.example']),
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertPrivateMcpResponse($response);
        self::assertAllowedMcpOrigin($response, 'https://client.example');
        self::assertSame(
            ['jsonrpc' => '2.0', 'error' => ['code' => -32600, 'message' => 'JSON-RPC batches are not supported.'], 'id' => null],
            json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR),
        );
        self::assertFalse($constructed);
        self::assertFalse($called);
    }

    /** The SDK's own refusal, for an application that runs the responder without the edge middleware. */
    #[DataProvider('batchBodyProvider')]
    public function test_the_sdk_itself_refuses_a_json_rpc_batch_without_running_it(string $body): void
    {
        $called = false;
        $server = SyntheticMcpServerFactory::make(static function () use (&$called): array {
            $called = true;

            return ['ok' => true];
        });
        $request = Request::create('/mcp', 'POST', server: $this->request([])->server->all(), content: $body);

        $response = (new StreamableHttpResponder)->run($request, $server, SdkMiddlewareProfile::forHardenedLaravelEdge(), 65_536);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(-32600, json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['error']['code']);
        self::assertFalse($called);
    }

    /** @return iterable<string, array{string}> */
    public static function batchBodyProvider(): iterable
    {
        $call = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'bridge.ping', 'arguments' => (object) []]];
        $initialize = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
            'protocolVersion' => '2025-03-26',
            'capabilities' => (object) [],
            'clientInfo' => ['name' => 'consumer-test', 'version' => '1.0.0'],
        ]];

        yield 'tools/call batch' => [json_encode([$call], JSON_THROW_ON_ERROR)];
        yield 'batch behind whitespace' => ["\n\t ".json_encode([$call, $call], JSON_THROW_ON_ERROR)];
        yield 'initialize batch' => [json_encode([$initialize], JSON_THROW_ON_ERROR)];
        yield 'empty batch' => ['[]'];
    }

    public function test_unsupported_handshake_protocol_is_rejected(): void
    {
        $response = (new McpHttpEndpoint(new StreamableHttpResponder))->run(
            $this->request([
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'initialize',
                'params' => [
                    'protocolVersion' => '1900-01-01',
                    'capabilities' => [],
                    'clientInfo' => ['name' => 'consumer-test', 'version' => '1.0.0'],
                ],
            ], protocol: '1900-01-01'),
            SyntheticMcpServerFactory::make(),
            new McpHttpPolicy(['https://client.example'], ['mcp.example']),
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertPrivateMcpResponse($response);
    }

    public function test_preflight_does_not_construct_the_server(): void
    {
        $called = false;
        $request = Request::create('/mcp', 'OPTIONS', server: [
            'HTTP_HOST' => 'mcp.example',
            'HTTP_ORIGIN' => 'https://client.example',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'Authorization, Mcp-Protocol-Version',
        ]);

        $response = (new McpHttpEndpoint(new StreamableHttpResponder))->run(
            $request,
            static function () use (&$called): Server {
                $called = true;

                return SyntheticMcpServerFactory::make();
            },
            new McpHttpPolicy(['https://client.example'], ['mcp.example']),
        );

        self::assertSame(204, $response->getStatusCode());
        self::assertFalse($called);
    }

    private function initialize(): Request
    {
        return $this->request([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-11-25',
                'capabilities' => (object) [],
                'clientInfo' => ['name' => 'consumer-test', 'version' => '1.0.0'],
            ],
        ]);
    }

    /** @param array<string, mixed> $message */
    private function request(array $message, ?string $session = null, string $protocol = '2025-11-25'): Request
    {
        $server = [
            'HTTP_HOST' => 'mcp.example',
            'HTTP_ORIGIN' => 'https://client.example',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
            'HTTP_MCP_PROTOCOL_VERSION' => $protocol,
        ];
        if ($session !== null) {
            $server['HTTP_MCP_SESSION_ID'] = $session;
        }

        return Request::create('/mcp', 'POST', server: $server, content: json_encode($message, JSON_THROW_ON_ERROR));
    }
}

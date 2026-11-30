<?php

namespace Bherila\McpLaravelBridge\Testing;

use Mcp\Server\Capability\Registry;
use Mcp\Schema\ServerCapabilities;
use Mcp\Schema\Tool;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Server;
use Mcp\Server\Session\SessionStoreInterface;

/** Small domain-free fixture for consumer transport conformance tests. */
final class SyntheticMcpServerFactory
{
    /**
     * @param callable(): array{ok: bool} $applicationService
     * @param SessionStoreInterface|null $sessions keeps handshake-era protocol sessions; without one,
     *                                             SDK 0.10 serves those clients without a session
     */
    public static function make(?callable $applicationService = null, ?SessionStoreInterface $sessions = null): Server
    {
        $registry = new Registry;
        $registry->registerTool(new Tool(
            name: 'bridge.ping',
            title: 'Bridge ping',
            inputSchema: [
                'type' => 'object',
                'properties' => (object) [],
                'additionalProperties' => false,
            ],
            description: 'Calls a synthetic transport-independent application service.',
            annotations: new ToolAnnotations(readOnlyHint: true),
            outputSchema: [
                'type' => 'object',
                'properties' => ['ok' => ['type' => 'boolean']],
                'required' => ['ok'],
                'additionalProperties' => false,
            ],
        ), $applicationService ?? static fn (): array => ['ok' => true]);

        $builder = Server::builder()
            ->setServerInfo('MCP Laravel Bridge conformance fixture', '1.0.0')
            ->setRegistry($registry)
            ->setCapabilities(new ServerCapabilities(tools: true));
        if ($sessions !== null) {
            $builder->setSession($sessions);
        }

        return $builder->build();
    }
}

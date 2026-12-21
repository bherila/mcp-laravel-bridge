<?php

namespace Bherila\McpLaravelBridge\CodeMode;

use Bherila\McpLaravelBridge\Mcp\ToolWithSecuritySchemes;
use LogicException;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Capability\RegistryInterface;
use Mcp\Server\RequestContext;
use stdClass;
use Throwable;

/** Adds only the shared read tools. Applications keep their existing direct-tool registration. */
final readonly class HybridTools
{
    /** @param list<array{type: string, scopes?: list<string>}> $securitySchemes Connection requirements. */
    public function __construct(
        private ReadCatalog $catalog,
        private array $securitySchemes,
        private ?QuickJsRunner $runner = null,
        private int $maxReplyBytes = 786432,
    ) {
        if ($maxReplyBytes < 256) {
            throw new LogicException('Allow at least 256 bytes for an error response.');
        }
    }

    public function register(RegistryInterface $registry): void
    {
        if (! $this->catalog->hasReads()) {
            return;
        }

        $string = ['type' => 'string', 'minLength' => 1, 'maxLength' => 256];
        // Operation results and program return values may be any JSON value, including null.
        $result = ['result' => new stdClass];
        $tools = [
            'search_operations' => [
                'Find reads',
                'Find available reads by query. Every word must match. Pass an exact name for schemas. Continue with offset equal to next_offset.',
                ['query' => $string, 'name' => $string, 'offset' => ['type' => 'integer', 'minimum' => 0]],
                [],
                self::objectSchema([
                    'operations' => ['type' => 'array', 'maxItems' => ReadCatalog::PAGE_SIZE, 'items' => self::objectSchema([
                        'name' => ['type' => 'string'],
                        'title' => ['type' => 'string'],
                        'description' => ['type' => 'string'],
                        'inputSchema' => ['type' => 'object'],
                        'outputSchema' => ['type' => ['object', 'null']],
                    ], ['name', 'title'])],
                    'next_offset' => ['type' => ['integer', 'null'], 'minimum' => 0],
                ], ['operations', 'next_offset']),
            ],
            'call_operation' => [
                'Run a read',
                'Call one read from search_operations by name with an input object. Use individual tools for writes.',
                ['name' => $string, 'input' => ['type' => 'object']],
                ['name'],
                self::objectSchema($result, ['result']),
            ],
        ];
        if ($this->runner?->available()) {
            $tools['execute_code'] = [
                'Combine reads',
                'Run a JavaScript function expression in QuickJS. Use api.call(name, input) for reads from search_operations. Return a JSON value. console.log lines come back too. Example: () => api.call("list_items", {}).length. Writes require individual tools.',
                ['code' => ['type' => 'string', 'minLength' => 1, 'maxLength' => QuickJsRunner::CODE_BYTES]],
                ['code'],
                self::objectSchema($result + [
                    'calls' => ['type' => 'integer', 'minimum' => 0],
                    'logs' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'logs_truncated' => ['const' => true],
                ], ['result', 'calls']),
            ];
        }

        foreach ($registry->getTools() as $tool) {
            if (isset($tools[$tool->name])) {
                throw new LogicException("A tool named [{$tool->name}] is already registered.");
            }
        }
        foreach ($tools as $name => [$title, $description, $properties, $required, $outputSchema]) {
            $registry->registerTool(new ToolWithSecuritySchemes(
                securitySchemes: $this->securitySchemes,
                name: $name,
                title: $title,
                inputSchema: self::objectSchema($properties, $required),
                outputSchema: $outputSchema,
                description: $description,
                annotations: new ToolAnnotations(readOnlyHint: true, destructiveHint: false),
            ), fn (RequestContext $context): CallToolResult => $this->handle($name, $context));
        }
    }

    private static function objectSchema(array $properties, array $required): array
    {
        return [
            'type' => 'object', 'properties' => $properties,
            'additionalProperties' => false, 'required' => $required,
        ];
    }

    private function handle(string $name, RequestContext $context): CallToolResult
    {
        $request = $context->getRequest();
        if (! $request instanceof CallToolRequest) {
            return self::reply(['error' => 'invalid_input'], true);
        }
        $args = $request->arguments;
        try {
            $body = match ($name) {
                'search_operations' => $this->catalog->search($args['query'] ?? '', $args['offset'] ?? 0, $args['name'] ?? null),
                'call_operation' => ['result' => $this->catalog->call($args['name'], $args['input'] ?? new stdClass)],
                'execute_code' => $this->runner?->run($args['code'], $this->catalog) ?? throw new ReadFailure('runner_unavailable'),
            };
            $reply = self::reply($body, false);
            if (strlen(json_encode($reply, JSON_THROW_ON_ERROR)) > $this->maxReplyBytes) {
                throw new ReadFailure('byte_limit');
            }

            return $reply;
        } catch (ReadFailure $failure) {
            $reply = self::reply($failure->toArray(), true);

            return strlen(json_encode($reply, JSON_THROW_ON_ERROR)) > $this->maxReplyBytes
                ? self::reply(['error' => $failure->getMessage()], true)
                : $reply;
        } catch (Throwable) {
            return self::reply(['error' => 'read_failed'], true);
        }
    }

    private static function reply(array $body, bool $failed): CallToolResult
    {
        return new CallToolResult(
            [new TextContent(json_encode($body, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION))],
            $failed,
            $body,
        );
    }
}

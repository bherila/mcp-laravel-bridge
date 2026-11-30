<?php

namespace Bherila\McpLaravelBridge\Mcp;

use Bherila\McpLaravelBridge\Json;
use Illuminate\Http\Request;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Server\RequestContext;

/**
 * Typed access to the raw MCP arguments of the request's one tools/call, including the
 * omitted/null and object/list distinctions that an `array` handler parameter loses.
 */
class RequestArguments
{
    /** @var array<string, array<string, mixed>> */
    private array $calls;

    /** @var list<array<string, mixed>> */
    private array $validationCalls;

    private int $validationCursor = 0;

    public function __construct(Request $request)
    {
        [$this->calls, $this->validationCalls] = $this->parse($request->getContent());
    }

    public function value(RequestContext $context, string $name, mixed $fallback): mixed
    {
        $request = $context->getRequest();
        if (! $request instanceof CallToolRequest) {
            return $fallback;
        }
        $arguments = $this->calls[$this->key($request->getId(), $request->name)] ?? null;

        return is_array($arguments) && array_key_exists($name, $arguments) ? $arguments[$name] : $fallback;
    }

    public function has(RequestContext $context, string $name): bool
    {
        $request = $context->getRequest();
        if (! $request instanceof CallToolRequest) {
            return false;
        }
        $arguments = $this->calls[$this->key($request->getId(), $request->name)] ?? null;

        return is_array($arguments) && array_key_exists($name, $arguments);
    }

    /**
     * @deprecated SDK 0.10 validates tool input in its JSON shape; nothing in the bridge calls this.
     * @return array<string, mixed>|null
     */
    public function nextValidationArguments(mixed $sdkArguments): ?array
    {
        for ($index = $this->validationCursor; $index < count($this->validationCalls); $index++) {
            $arguments = $this->validationCalls[$index];
            if ($this->sdkShape($arguments) === $sdkArguments) {
                $this->validationCursor = $index + 1;

                return $arguments;
            }
        }

        return null;
    }

    /** @return array{array<string, array<string, mixed>>, list<array<string, mixed>>} */
    private function parse(string $content): array
    {
        // A JSON-RPC batch decodes to an array, not an object. The SDK and McpHttpSecurityMiddleware
        // refuse batches, so their entries are never read as the arguments of a call that runs.
        $message = Json::decodeRaw($content);
        if (! is_object($message)
            || ($message->method ?? null) !== 'tools/call'
            || (! is_int($message->id ?? null) && ! is_string($message->id ?? null))
            || ! is_object($message->params ?? null)
            || ! is_string($message->params->name ?? null)
            || ! is_object($message->params->arguments ?? null)) {
            return [[], []];
        }
        $arguments = Json::objectProperties($message->params->arguments);

        return [[$this->key($message->id, $message->params->name) => $arguments], [$arguments]];
    }

    /** @param array<string, mixed> $arguments */
    private function sdkShape(array $arguments): mixed
    {
        return json_decode(json_encode($arguments, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
    }

    private function key(string|int $id, string $tool): string
    {
        return get_debug_type($id).':'.$id."\0".$tool;
    }
}

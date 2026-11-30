<?php

namespace Bherila\McpLaravelBridge\Mcp;

use Psr\Log\LoggerInterface;

/**
 * Validates tool input in its original JSON shape.
 *
 * Since mcp/sdk 0.10 the SDK itself keeps the JSON types of `tools/call` arguments and
 * validates them as objects, so this validator no longer substitutes the wire arguments:
 * a substitution could only ever replace a tool's structured output. It behaves as
 * LocalOnlySchemaValidator and is kept so existing bindings keep resolving.
 *
 * @deprecated use LocalOnlySchemaValidator
 */
final class OriginalShapeSchemaValidator extends LocalOnlySchemaValidator
{
    public function __construct(LoggerInterface $logger, RequestArguments $requestArguments)
    {
        parent::__construct($logger);
    }
}

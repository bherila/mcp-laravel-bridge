<?php

namespace Bherila\McpLaravelBridge\Http;

use Psr\Http\Server\MiddlewareInterface;

/** Selects only lifecycle middleware not already enforced at the Laravel edge. */
final class SdkMiddlewareProfile
{
    /** @return list<MiddlewareInterface> */
    public static function forHardenedLaravelEdge(): array
    {
        // The SDK classifies protocol eras before applying its own handshake
        // version middleware. An edge ProtocolVersionMiddleware would reject
        // valid modern requests.
        return [new PrevalidatedRequestMiddleware];
    }
}

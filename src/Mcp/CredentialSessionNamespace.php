<?php

namespace Bherila\McpLaravelBridge\Mcp;

use Illuminate\Http\Request;
use LogicException;

final class CredentialSessionNamespace
{
    public static function prefix(Request $request, string $prefix, string $guard = 'api'): string
    {
        return $prefix.hash('sha256', self::identity($request, $guard)).'_';
    }

    /**
     * A stable, non-secret principal for the current credential, for the SDK's session binding.
     * It is derived from the same identity as prefix(), and fails closed in the same way.
     */
    public static function principal(Request $request, string $guard = 'api'): string
    {
        return hash('sha256', self::identity($request, $guard));
    }

    private static function identity(Request $request, string $guard): string
    {
        $bearer = $request->bearerToken();
        if (is_string($bearer) && $bearer !== '') {
            return $bearer;
        }

        $token = $request->user($guard)?->token();
        $attributes = is_object($token) && method_exists($token, 'toArray') ? $token->toArray() : [];
        $tokenId = is_array($attributes) ? ($attributes['oauth_access_token_id'] ?? null) : null;
        if (is_string($tokenId) && $tokenId !== '') {
            return $tokenId;
        }
        if (is_object($token)) {
            return 'transient-'.spl_object_id($token);
        }

        throw new LogicException('MCP session storage requires an authenticated credential namespace.');
    }
}

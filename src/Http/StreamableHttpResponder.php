<?php

namespace Bherila\McpLaravelBridge\Http;

use GuzzleHttp\Psr7\HttpFactory;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Mcp\Server\Server;
use Mcp\Server\Transport\StreamableHttpTransport;
use Psr\Http\Server\MiddlewareInterface;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\Response;

final class StreamableHttpResponder
{
    /**
     * @param list<MiddlewareInterface>|null $middleware null selects the SDK's secure defaults
     * @param string|null $principal who the application authenticated the request as. A protocol
     *                               session then serves only that principal; see CredentialSessionNamespace::principal().
     */
    public function run(Request $request, Server $server, ?array $middleware, int $maxBodyBytes, ?string $principal = null): Response
    {
        if ($principal === '') {
            throw new InvalidArgumentException('An MCP session principal must be a non-empty string.');
        }
        $httpFactory = new HttpFactory;
        $psrRequest = (new PsrHttpFactory($httpFactory, $httpFactory, $httpFactory, $httpFactory))
            ->createRequest($request);
        if ($principal !== null) {
            $psrRequest = $psrRequest->withAttribute(StreamableHttpTransport::PRINCIPAL_ATTRIBUTE, $principal);
        }
        $transport = new StreamableHttpTransport(
            request: $psrRequest,
            responseFactory: $httpFactory,
            streamFactory: $httpFactory,
            middleware: $middleware,
            maxBodyBytes: $maxBodyBytes,
        );
        $response = $server->run($transport);
        $streamed = str_starts_with(strtolower($response->getHeaderLine('Content-Type')), 'text/event-stream');

        return (new HttpFoundationFactory)->createResponse($response, $streamed);
    }
}

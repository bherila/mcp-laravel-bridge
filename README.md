# MCP Laravel Bridge

Shared, domain-neutral infrastructure for Bherila Laravel applications that expose an explicit MCP catalog over a canonical versioned REST API.

The package provides:

- an in-process REST transport that forwards only bearer credentials, caller address, and explicitly allow-listed headers;
- JSON, multipart upload, request-binding restoration, and temporary-file cleanup support;
- OpenAPI operation-to-request/response schema resolution with transitive local reference packaging;
- original-wire MCP argument preservation, strict reflected input schemas, and privacy-safe runtime output validation;
- Streamable HTTP PSR/Laravel response conversion and credential-isolated session namespaces.
- a hardened Laravel HTTP edge profile with exact Origin and independent Host
  enforcement, bounded single-message envelopes (JSON-RPC batches are refused),
  private responses, and SDK middleware selection;
- a synthetic fixture server and assertions for application conformance tests.

Applications own authorization, domain actions, response content, write-flag configuration and server instructions. Since 0.3, an application can declare each operation once in a capability registry. The package then derives the MCP tools and the availability view from that declaration; OpenAPI and routing follow in 0.4. It never exposes an operation the application did not declare.

## Selective Code Mode

[Keep individual tools alongside searchable reads and optional JavaScript](docs/code-mode.md).
Applications choose which reads to group. Writes retain individual approval. Existing
registrations require no changes, and search and single reads run on PHP alone.

## Installation

The package supports PHP 8.3–8.5, Laravel 12/13, and the official PHP MCP SDK
0.10 (`mcp/sdk ^0.10.0`). Applications still on SDK 0.7 or 0.9 stay on bridge
0.6; see [Upgrading to 0.7](#upgrading-to-07). Install it as a runtime dependency:
MCP routes must continue to work after `composer install --no-dev`.

```bash
composer require bherila/mcp-laravel-bridge:^0.7.0
```

If Composer cannot yet discover a new release through Packagist, declare the
public VCS repository in the consuming application's root `composer.json`:

```json
{
  "repositories": [
    {"type": "vcs", "url": "https://github.com/bherila/mcp-laravel-bridge"}
  ]
}
```

## Hardened HTTP integration

Use `McpHttpSecurityMiddleware` outside OAuth/authentication middleware so that
preflight responses, authentication challenges, and failures receive the same
CORS and private-cache policy. Bind one policy in the application container;
closure-backed lists are re-evaluated on every request and are suitable for
long-lived workers.

```php
use Bherila\McpLaravelBridge\Http\McpHttpPolicy;

$this->app->singleton(McpHttpPolicy::class, fn () => new McpHttpPolicy(
    allowedOrigins: fn (): array => config('agent_api.mcp_allowed_origins', []),
    allowedHosts: fn (): array => [McpHttpPolicy::hostFromUrl((string) config('app.url'))],
    maxRequestBodyBytes: (int) config('agent_api.mcp_max_body_bytes', 262_144),
    maxResponseBodyBytes: (int) config('agent_api.mcp_max_response_bytes', 1_048_576),
));
```

The bridge handles MCP transport. The application selects a token validator
and enforces account eligibility and operation permissions. Browser login alone
does not authorize an MCP request. Keep each MCP URL distinct from the REST
audience, even when both routes call the same handler.

This example uses the [auth-laravel multi-resource preset](https://github.com/bherila/auth-laravel/blob/main/README.md#several-protected-resources-rest-and-mcp)
with a resource named `mcp` for `/api/v1/mcp`. Declare the expected resource
before authentication so the 401 challenge names this endpoint. Use the same
order with a different validator if a separate service issues the tokens.

```php
use Bherila\McpLaravelBridge\Http\McpHttpSecurityMiddleware;
use BWH\Auth\Http\Middleware\ExpectOAuthResource;
use Laravel\Passport\Http\Middleware\CheckToken;

Route::match(['POST', 'DELETE'], '/api/v1/mcp', AgentMcpController::class)
    ->middleware([
        McpHttpSecurityMiddleware::class,
        ExpectOAuthResource::class.':mcp',
        'auth:api',
        CheckToken::using('mcp:use'),
        'throttle:60,1,mcp',
    ]);
Route::options('/api/v1/mcp', AgentMcpController::class)
    ->middleware(McpHttpSecurityMiddleware::class);
```

Browser origins are canonical HTTP(S) origins. Scheme and non-default port are
part of the match; host and scheme casing is normalized. Default `:80` and
`:443` are omitted to match browser Origin serialization. Wildcards, paths,
userinfo, query strings, and fragments are rejected. Native clients without an
Origin remain supported.

The service Host is checked separately even when Origin is present. Allowed
Hosts are exact authorities (`host` or `host:port`) and must come from trusted
application/resource configuration. Browser origins never expand this list.
`hostFromUrl()` is the supported derivation helper and preserves non-default
ports. The bridge deliberately ignores `Forwarded` and `X-Forwarded-Host`;
configure Laravel trusted proxies and the externally accepted authority
explicitly instead of trusting arbitrary forwarded headers.

Query-string bearer tokens/API keys are rejected. The edge never logs request
arguments, results, credentials, or URLs. Every response is marked private,
`no-store`, and `nosniff`; approved browser callers receive MCP session/version
plus `Mcp-Method`, `Mcp-Name`, and `WWW-Authenticate` exposure. The default
preflight policy accepts the corresponding MCP 2026 request headers, including
`Mcp-Name`; custom header lists are deduplicated case-insensitively. An
unapproved OPTIONS request returns 204 with no `Access-Control-Allow-Origin`,
while an unapproved non-OPTIONS request is rejected before execution.

Controllers can either route-register the middleware and use the responder, or
use `McpHttpEndpoint` as the all-in-one composition:

```php
public function __invoke(
    Request $request,
    AgentMcpServerFactory $servers,
    McpHttpEndpoint $endpoint,
    McpHttpPolicy $policy,
): Response {
    return $endpoint->run(
        $request,
        fn (Request $request): Server => $servers->make($request),
        $policy,
    );
}
```

The server factory form ensures invalid requests and OPTIONS preflights do not
construct an authenticated server. A preconstructed `Server` remains supported
for simple endpoints. Do not apply both integrations to the same route. With route middleware, call
`StreamableHttpResponder::run()` using
`SdkMiddlewareProfile::forHardenedLaravelEdge()`, which lets the transport
classify the modern lifecycle before applying its handshake-only checks.

JSON-RPC batches are refused. MCP removed batching in `2025-06-18` and SDK 0.10
refuses a JSON array body on every protocol revision, including `2025-03-26`.
`McpHttpSecurityMiddleware` answers a POST whose body is a JSON array with HTTP
400 and a JSON-RPC `-32600` error (`id: null`) before the server is constructed,
so a client that still batches gets a clean protocol error and nothing runs.
Send each message as its own POST.

Request bodies are bounded by both an early Content-Length check and the SDK's
bounded reader. Non-streaming responses and known-length streams are bounded at
the Laravel edge. Applications must additionally keep each tool output schema
closed and bounded (`maxLength`, `maxItems`, and closed object properties),
which bounds individual messages carried by a long-lived SSE response.

For consumer tests, `SyntheticMcpServerFactory::make()` supplies a domain-free
`bridge.ping` tool whose handler directly invokes a callable application
service. `McpHttpConformanceAssertions` checks the common privacy and CORS
contract. This pattern intentionally avoids internal HTTP re-entry:

```php
$server = SyntheticMcpServerFactory::make(
    fn (): array => $applicationService->ping(),
);
```

## Tool authentication metadata

`ToolWithSecuritySchemes` extends the official PHP SDK's `Tool` value object so
applications can publish current-client per-tool authentication requirements
without rewriting `tools/list` responses. It emits both the top-level
`securitySchemes` field and the identical `_meta.securitySchemes` compatibility
mirror required by the [OpenAI authentication
flow](https://developers.openai.com/plugins/build/auth) and [tool metadata
reference](https://developers.openai.com/plugins/reference). Register it through
the SDK registry or `Server::builder()->add()` just like an SDK `Tool`:

```php
use Bherila\McpLaravelBridge\Mcp\ToolWithSecuritySchemes;

$tool = new ToolWithSecuritySchemes(
    securitySchemes: [[
        'type' => 'oauth2',
        'scopes' => ['mcp:use', 'records:read'],
    ]],
    name: 'records.list',
    title: 'List records',
    // Declare empty JSON object schemas as objects, not PHP lists.
    inputSchema: ['type' => 'object', 'properties' => (object) []],
    description: 'Lists authorized records.',
    annotations: $annotations,
);

$registry->registerTool($tool, $handler);
```

Only `noauth` and `oauth2` schemes are accepted. Scheme counts, aggregate scope
counts, individual RFC 6749 scope tokens, and serialized size are bounded.
Unknown fields, duplicate schemes/scopes, and conflicting compatibility mirrors
fail closed. This metadata never authorizes an invocation: applications must
still validate the bearer token, issuer, audience/resource, expiry, revocation,
client, and scopes before accessing data.

This adapter is needed because the official SDK's `Tool` schema does not expose
the top-level field. Prefer the upstream SDK representation once one is released
and proven compatible. Invalid metadata throws the SDK's
`Mcp\Schema\Exception\InvalidArgumentException`, as `Tool` itself does.

Pass `null` as `StreamableHttpResponder::run()`'s middleware argument only when
using the SDK's local-only defaults. Public Laravel routes should use the
hardened edge profile above. Do not place
`ProtocolVersionMiddleware` in a custom edge stack: the SDK applies it only
after classifying handshake-era requests, allowing the same endpoint to serve
the modern `2026-07-28` lifecycle.

## Schemas and safe validation

`LocalOnlySchemaValidator` is the transport-independent validation seam. SDK
0.10 validates tool input in its JSON shape, so `{}` and `[]` stay distinct
without help. `OriginalShapeSchemaValidator` is deprecated and now behaves as
`LocalOnlySchemaValidator`. `RequestArguments` still gives a handler the wire
arguments of the request's tools/call, including omitted versus null and
object versus list, which an `array` handler parameter loses. It reads no
arguments from a batch. Both validators reject non-fragment `$ref`
values before Opis can resolve them, and use a null upstream logger so internal
validation errors cannot log payloads or schemas. The optional application
logger receives metadata only.

`SchemaCatalog` packages transitive OpenAPI component references into local
`$defs` and now rejects every external, file, or relative reference. Generated
tool schemas therefore remain self-contained and cannot initiate network or
filesystem retrieval.

### Schema traversal and 0.6 migration

The internal traversal recognizes schema-bearing keywords: combinators and
conditionals, properties/patternProperties, `$defs`/definitions/dependentSchemas,
items/prefixItems, additional/unevaluated properties/items, contains,
propertyNames and contentSchema. Legacy tuple items and schema dependencies
are traversed too; property-dependency name lists remain data. Instance-valued
const/enum/default/example/examples and extension values are never traversed.
Object/list distinctions in document literals are preserved, including numeric
object keys and empty objects. Use `(object) []` when declaring a literal empty
object in PHP; `[]` is a literal empty list outside schema/map positions.

Public `SchemaCatalog::schema()`/`SchemaRef::resolve()` array facades are retained.
An empty schema root is represented by an empty PHP array there and serialized
as `{}` at the bridge's document/MCP/validation boundaries. Component closures
preserve empty objects and booleans for OpenAPI generation; top-level boolean
MCP tool schemas are explicitly unsupported. Existing component-owned `$defs`
are retained when packaging, with conflicting generated names refused.

Version 0.6 corrects generated documents that formerly rewrote literal data or
emitted empty schemas as `[]`. Review snapshot differences; do not automatically
rewrite a shipped contract. The catalog's supported references remain
`#/components/schemas/…`; local fragment/anchor/dynamic relocation is tracked in
#7. The validator retains its existing fragment-only policy. Neither path loads
external schemas from the network or filesystem. No SDK range changes accompany
this correction.

## Sessions

SDK 0.10 serves handshake-era clients over Streamable HTTP without protocol
sessions unless the server calls `Builder::setSession()`. Without one,
`initialize` returns no `Mcp-Session-Id`, later requests run on an ephemeral
session, and `GET`/`DELETE` get 405. That suits PHP-FPM, where an in-memory
store does not survive between requests. Server-to-client requests, resource
subscriptions and `logging/setLevel` need a session. To keep sessions, give the
builder a shared store, such as a `Psr16SessionStore` over the application
cache, prefixed per credential.

`CredentialSessionNamespace::prefix()` hashes the current bearer/access-token
identity. It fails closed when no credential identity is available rather than
sharing one anonymous session namespace. Protocol sessions carry negotiation
state only; applications must keep durable jobs and leases in their own stores
and re-check authorization on every claim, read, download, and completion.

SDK 0.10 also binds each session to the principal that opened it, and answers
another principal's request with 404. Laravel authenticates before the SDK sees
the request, so pass the principal to the bridge:

```php
return $endpoint->run(
    $request,
    fn (Request $request): Server => $servers->make($request),
    $policy,
    fn (Request $request): string => CredentialSessionNamespace::principal($request),
);
```

`StreamableHttpResponder::run()` takes the same value as its `principal`
argument. Like the server factory, the closure runs only for a request the edge
accepts. `CredentialSessionNamespace::principal()` is a SHA-256 of the same
identity as `prefix()`. Without a principal, sessions are bound to no principal,
and the credential prefix is the only isolation.

## Upgrading to 0.7

Version 0.7 requires `mcp/sdk ^0.10.0` and drops SDK 0.7 and 0.9. Move the
application to both at once:

1. Require `bherila/mcp-laravel-bridge:^0.7.0` and `mcp/sdk:^0.10.0`, and update
   SDK imports to the split namespaces: `Mcp\Server` becomes
   `Mcp\Server\Server`, `Mcp\Capability\*` becomes `Mcp\Server\Capability\*`,
   and `Mcp\Exception\*` moves to `Mcp\Server\Exception\*` (or
   `Mcp\Schema\Exception\*`). See the SDK's 0.10 changelog for the full map.
2. Decide on protocol sessions. To keep them, call `Builder::setSession()` with
   a shared store (see [Sessions](#sessions)). Sessions opened before the
   upgrade get 404, and clients open new ones.
3. Pass a principal to `McpHttpEndpoint::run()` or
   `StreamableHttpResponder::run()` so sessions are bound to the caller.
4. Stop sending JSON-RPC batches. They now get HTTP 400 with `-32600`.
5. Code catching `InvalidArgumentException` from `ToolWithSecuritySchemes`
   catches `Mcp\Schema\Exception\InvalidArgumentException`.
6. Tests that read `Mcp-Session-Id` from a `SyntheticMcpServerFactory` server
   pass a store (`make(sessions: new InMemorySessionStore)`), or stop expecting one.

Nested tool arguments now reach handlers as `\stdClass` for parameters that
are untyped, `mixed`, `object` or `\stdClass`; `array` parameters still get
arrays. Arguments that do not fit a parameter get `-32602` instead of `-32603`.

## Upgrading from 0.1

Version 0.2.0 retains the existing transport, schema catalog, tool definition,
and validation APIs. Consumers should move to `^0.2.0`, bind
`McpHttpPolicy`, replace application-owned Origin/Host middleware with
`McpHttpSecurityMiddleware`, and use
`SdkMiddlewareProfile::forHardenedLaravelEdge()` instead of constructing
`ProtocolVersionMiddleware` directly. See [CHANGELOG.md](CHANGELOG.md) for the
session and schema-validation fail-closed changes to account for during the
upgrade.

## Long-lived workers

The internal REST transport temporarily replaces Laravel's container-bound request while an in-process subrequest runs and always restores it after success or failure. This is safe under normal PHP request execution. Concurrently interleaved requests in the same process (including an Octane task model that permits interleaving during dispatch) are not supported; deploy the bridge in a non-interleaving request context or provide an isolated transport adapter.


## Capability registry

Declare each agent operation once. The package derives MCP tools, security schemes, annotations and an availability view with reasons. OpenAPI generation and route binding arrive in 0.4.

```php
use Bherila\McpLaravelBridge\Capabilities\{Effect, IdempotencyKey, McpBinding, Operation, OperationRegistry, Requirement, RestBinding, SchemaRef, WriteSafety};

$registry = (new OperationRegistry)->register(new Operation(
    id: 'things.create',
    title: 'Create thing',
    description: 'Create a thing.',
    effect: Effect::LocalWrite,
    requirement: new Requirement(scopes: ['things:write'], flags: ['writes']),
    safety: new WriteSafety(idempotencyKey: IdempotencyKey::HeaderAndArgument, expectedVersion: true),
    rest: new RestBinding('POST', '/things', routeName: 'api.things.store', successStatuses: [201]),
    mcp: new McpBinding(handler: [ThingTools::class, 'create']),
    input: SchemaRef::requestOf('things.create'),   // spec-first; or an inline array (code-first)
    output: SchemaRef::responseOf('things.create'),
));
```

- **`Availability`** takes your `Principal` adapter (scopes, permissions, groups), `DeploymentFlags` (`ConfigDeploymentFlags` supports nested cutovers and a first-party bypass) and an optional `OperationPolicy`.
  - `evaluate($principal)` returns the available operations, plus the withheld ones with a reason an agent can relay.
  - `implemented()` is the flags-only view that server capabilities should advertise.
- **`OperationToolFactory`** turns available operations into `ToolWithSecuritySchemes`, or into `ToolDefinition`s for an existing server factory. Pass `connectionScopes: ['mcp:use']` (or whatever your MCP endpoint checks) so every advertised scheme includes it.
- **Requirements:** `new Requirement([...scopes])` (All or Any rule), permissions, a group and deployment flags. `Requirement::publicAccess()` needs nothing. `Requirement::authenticated()` needs any credential and no particular scope, e.g. self-revocation. Implement `AuthenticatedPrincipal::isAuthenticated()` for it; a plain `Principal` is withheld with reason `unauthenticated`.
- **Deriving an operation:** `$operation->with(rest: new RestBinding('GET', '/things'))` returns a copy with those fields replaced and every other field kept.
- **Spec-first:** `SchemaCatalog::operations()` lists every documented operation with its method, path and `security` as written. `security` is `[]` when explicitly public and `null` when absent. Use it to register the REST operations no tool fronts.
- **Contract test:** pin `$registry->contractViolations() === []` in a test.

### OpenAPI document

`OpenApiDocumentBuilder` generates the REST contract from the registry. Every URL comes from `OpenApiSettings`, so take them from the application's configuration, never a literal host:

```php
$builder = new OpenApiDocumentBuilder($registry, new OpenApiSettings(
    title: 'Things API',
    version: '1',
    serverUrl: config('bherila-auth.oauth_server.resource'),
    authorizationUrl: config('bherila-auth.oauth_server.authorization_endpoint'),
    tokenUrl: config('bherila-auth.oauth_server.token_endpoint'),
    scopes: Scopes::descriptions(),
    connectionScopes: ['mcp:use'],        // operations needing these are OAuth-only
    extraMediaTypes: ['application/toon'], // optional, beside application/json
), $catalog);                              // a SchemaCatalog when operations use SchemaRef

return response()->json($builder->full()); // or ->filtered($availability, $principal)
```

- **Security:** each operation lists its alternatives.
  - OAuth with all the scopes at once, or one alternative per scope for an `Any` rule.
  - A personal API token, unless the operation needs a connection scope.
  - Nothing for a public operation.
  - OAuth with no scopes for `Requirement::authenticated()`.

  A credentialed operation that no offered scheme can carry is refused, so it never reads as public.
- **Parameters and bodies:** path parameters come from `RestBinding::$pathParameters`. A GET, HEAD or DELETE input becomes query parameters; any other input becomes the request body. An `Idempotency-Key` header parameter is added for header idempotency keys.
- **Extensions:** effect, idempotency, write safety, MCP tool name and dependencies are emitted under `x-agent-…`, with the prefix configurable. Declared `extensions` are added too.
- **Spec-first migration:** `OpenApiDocumentBuilder::differences($builder->full(), $shippedPath)` lists JSON-pointer mismatches against a shipped document. Switch to generation when the list is empty; `write()` saves the result.

#### Reproducing a hand-written document (0.4.1)

Every option below is opt-in; with none set, the document is byte for byte what 0.4.0 generated.

```php
new RestBinding('DELETE', '/things/{thing}',
    description: 'Deletes one thing at its current version.', // or false for none; null keeps the operation's
    parameters: ['ThingId', 'IdempotencyKey', ['name' => 'reason', 'in' => 'query', 'schema' => ['type' => 'string']]],
    requestSchema: SchemaRef::openApi('ExpectedVersion'),     // the REST body; also how a DELETE documents one; false for none
    responseSchema: SchemaRef::openApi('Deletion'),           // when the REST response differs from the MCP output
    responseDescriptions: [200 => 'Thing deleted'],
    responses: [404 => 'NotFound', 200 => [/* a whole response object, e.g. a binary download */]],
    requestBodyRequired: true,
);

new OpenApiSettings(...,
    summaries: false,            // no summary unless a binding declares one
    agentExtensions: false,      // no x-agent-*; an operation's own `extensions` are still emitted
    parameters: ['ThingId' => [...], 'IdempotencyKey' => [...]],   // components/parameters
    responses: ['Error' => [...], 'NotFound' => [...]],            // components/responses
    sharedResponses: ['default' => 'Error'],                      // added to every operation
    apiTokenBearerFormat: 'JWT', oauthDescription: '...', refreshUrl: false,
);
```

- **Declared parameters** are exact and ordered: a string names a component (emitted as `$ref`), an array is inlined. They must cover every path placeholder once, mark path parameters required, and document the `Idempotency-Key` header the operation reads. With them, a GET or DELETE input is no longer turned into query parameters.
- **Responses** are the success statuses, then the binding's `responses` (replacing a success response of the same status), then `sharedResponses` for statuses still undescribed.
- **References** in declared fragments must resolve: a schema through the `SchemaCatalog` (and it is carried into `components/schemas`), a parameter or response through the settings. External references are refused.
- **Drift check:** `OperationRegistryAssertions::assertOpenApiDocumentMatches($builder->full(), $checkedPath)` fails when a checked copy differs from the generated document in content or bytes. `UPDATE_OPERATION_SNAPSHOTS=1` rewrites it.

### Payload codecs (0.4.2)

An application that also speaks an encoding other than JSON (for example a compact text format for language-model clients) implements `PayloadCodec` and binds the collection:

```php
$this->app->instance(PayloadCodecs::class, new PayloadCodecs(new ToonCodec)); // the bridge ships no codec
```

- **Routes:** with a non-empty collection bound, `Route::operation()` adds `NegotiatePayload` after the gate. A body in a codec's media type is decoded into the JSON input the controller already reads, where the operation takes a JSON (or `+json`) body or lists that type. Otherwise it is refused with 415, including a body sent to an operation that documents none; a body the codec rejects with `InvalidArgumentException` gets 400. A JSON response, errors included, is re-encoded when the `Accept` header ranks a codec's type above JSON; one with an integer beyond PHP's range stays JSON, and validators of the JSON bytes (`ETag`, digests) are dropped. JSON stays the default and wins ties, gate refusals stay JSON, and negotiated routes add `Vary: Accept`.
- **Document:** `new OpenApiDocumentBuilder($registry, $settings, $catalog, $codecs)` offers each codec's type beside every JSON request and response body. `extraMediaTypes` still works; `mediaTypesWithoutCodec()` lists declared types nothing serves.
- **Test:** `assertMediaTypesHaveCodecs($registry, $settings, $codecs)` fails on a declared type (an extra media type or a binding's request type) with no codec, beyond the types Laravel parses itself.

With no codec bound, routes and documents are exactly as in 0.4.1.

### REST routes and the gate

```php
OperationRoutes::macro();                       // once, e.g. in a service provider
Route::prefix('api/v1')->name('api.')->group(function () {
    Route::operation('things.list', [ThingController::class, 'index']);
});
```

`Route::operation()` registers the route from the operation's REST binding and adds `GateOperation:<id>`. A declared `routeName` is the route's full name, including any enclosing group's prefix. Without one, the route is named after the operation id. Path parameters come from the path's placeholders and take their schemas from the input.

The middleware evaluates the container's `Availability` for the principal your bound `PrincipalResolver` returns. A withheld operation answers with `{message, operation, reason, detail}`:
- **401** when no credential authenticated the caller;
- **403** otherwise, with an RFC 6750 `insufficient_scope` challenge naming the missing scopes.

### Test helpers

`use Bherila\McpLaravelBridge\Testing\OperationRegistryAssertions;` in a feature test:

- `assertOperationRegistryContract($registry, $builder, ['mcp:use'])`: no contract violations, declared route names exist, and every non-connection operation accepts both OAuth and API tokens.
- `assertWebRoutesClassified($registry, $classification)`: every state-changing web route is classified as one of:
  - `operation:<id>`;
  - `mcp-only:<id>`;
  - `missing`;
  - `web-only:<reason>`;
  - `deliberate:<reason>`.

  It fails on an unclassified route, a stale entry, or an `mcp-only` entry whose REST binding has landed.
- `assertScopeInventory($registry, $path)` and `assertVisibilitySnapshot($visibleByPrincipal, $path)`: reviewed JSON snapshots. Run with `UPDATE_OPERATION_SNAPSHOTS=1` to rewrite one for an intended change.

# Changelog

## 0.8.0 - 2026-12-21

Additive: existing registrations are unchanged until an application opts in.

- Add opt-in read discovery, single reads and a bundled QuickJS runner. Applications
  can keep selected reads listed individually alongside all direct write tools. See
  [the integration guide](docs/code-mode.md).
- A failed script reports what went wrong and on which line, and `console.log` output
  returns with the result or the failure. Both are bounded.
- A dispatcher can explain a refusal with `ReadFailure`. Every other exception still
  reaches the client as `read_failed`.

## 0.7.1 - 2026-12-21

- Allow PHP 8.6 and later 8.x releases (`php: ^8.3`, was `>=8.3 <8.6`). CI now
  tests PHP 8.6, including the psr7 v3 job.

## 0.7.0 - 2026-11-30

Requires `mcp/sdk ^0.10.0` and drops SDK 0.7 and 0.9. This is a minor release:
an application must adopt the bridge and the SDK together, and one still on SDK
0.7 or 0.9 stays on 0.6. See "Upgrading to 0.7" in the README.

- Use the SDK's split namespaces (`Mcp\Server\Server`, `Mcp\Server\Capability\*`,
  `Mcp\Server\Exception\*`, `Mcp\Schema\*`). Public signatures that took or
  returned `Mcp\Server` now name `Mcp\Server\Server`.
- **JSON-RPC batches are refused.** `McpHttpSecurityMiddleware` answers a POST
  whose body is a JSON array with HTTP 400 and a JSON-RPC `-32600` error before
  the server is constructed, matching the SDK, which refuses batches on every
  revision. `RequestArguments` reads no arguments from a batch.
- `McpHttpEndpoint::run()` and `StreamableHttpResponder::run()` take an optional
  `principal` (a string, or for the endpoint a closure run only for an accepted
  request), which the SDK uses to bind each protocol session to its opener.
  `CredentialSessionNamespace::principal()` derives one from the credential.
  An empty principal is refused.
- `SyntheticMcpServerFactory::make()` takes an optional session store. Without
  one, the fixture follows SDK 0.10 and serves handshake-era clients without a
  session.
- `ToolWithSecuritySchemes` throws `Mcp\Schema\Exception\InvalidArgumentException`,
  as the SDK's `Tool` does.
- `OriginalShapeSchemaValidator` and `RequestArguments::nextValidationArguments()`
  are deprecated. SDK 0.10 validates tool input in its JSON shape, so the
  validator no longer substitutes wire arguments and behaves as
  `LocalOnlySchemaValidator`.
- `ValidatedCallToolHandler` validates a present null structured result, and
  skips only an absent one.
- CI drops the SDK 0.7 and 0.9 lanes.

## 0.6.0 - 2026-11-12

Schema-position correctness release (#8, #25, #28). Generated JSON may change;
review OpenAPI snapshots and consumer assumptions before upgrading from 0.5.

- Share schema-bearing traversal between validation, catalog packaging, OpenAPI
  generation and MCP schema serialization. Literal const/enum/default/example(s)
  and extension data are opaque: reference-shaped fields and JSON kinds survive.
- Preserve nested empty schemas/maps and booleans, including an empty component
  through generated documents and the MCP output-schema boundary. Public PHP
  array-returning APIs remain arrays; an empty root is explicitly normalized to
  `{}` at schema serialization/validation boundaries. Top-level boolean MCP
  schemas remain unsupported rather than being weakened to an empty schema.
- Preserve nonconflicting component-owned `$defs` when transitive definitions
  are added; reject collisions. Actual external schema references still fail
  closed before resolution, including references in component closures.
- Catalog reference support remains component-only. Local fragments, anchors,
  dynamic/recursive relocation (#7) and SDK 0.10 remain separate work.

## 0.5.1 - 2026-11-12

- Exclude the SDK 0.8 line affected by [GHSA-f4rf-6ghj-mhr6](https://github.com/modelcontextprotocol/php-sdk/security/advisories/GHSA-f4rf-6ghj-mhr6). SDK 0.7 compatibility remains available; SDK 0.9 is the current supported line.
- Exercise SDK 0.9 explicitly in CI and audit each resolved dependency set, including the lowest-dependency and SDK 0.7 compatibility jobs. SDK 0.10 remains excluded pending its namespace/session migration.

## 0.5.0 - 2026-11-03

Allows `mcp/sdk` 0.9 alongside 0.7 and 0.8. This is a minor release so that an application on `^0.4.x` that does not pin `mcp/sdk` cannot move to 0.9 by accident during an unrelated `composer update`.

- `ValidatedCallToolHandler` keeps its refusal on SDK 0.9, which validates tool output itself and answers a mismatch with an error result naming the failing properties. The client still gets only the configured failure message, and the drift warning is still logged. On 0.9 that warning's `keywords` is `['output-schema']`, because the SDK's result doesn't carry the failing keywords.
- On 0.9 the SDK also logs the failure, with its validation errors, to the logger given to `CallToolHandler`. Pass a logger that may receive them.
- `LocalOnlySchemaValidator` passes its logger by name, because 0.9 added a first constructor argument. An application constructing `SchemaValidator` directly with a positional logger must do the same.

## 0.4.4 - 2026-11-02

Fixes a regression in 0.4.3. **Skip 0.4.3 if your `apiPrefix` includes a scheme and host.**

- **`InternalAgentApiTransport`** leaves an `apiPrefix` that already has an origin unchanged, as it did before 0.4.3. In 0.4.3, the outer origin was added in front of it, so the internal request had the wrong host and path, and tool calls returned 404.

## 0.4.3 - 2026-11-02

Absolute URLs generated during an MCP tool call now use the client's origin (#31).

- **`InternalAgentApiTransport`** builds its internal request from the outer request's scheme and raw `Host` header. Before, URLs generated during dispatch used `http://localhost`, so signed URLs were unusable by remote clients. Applications don't need to change anything.
- **Behavior change:** a consuming route that reads the host, scheme or port during dispatch now sees the real values instead of `localhost`, `http` and `80`.
- `X-Forwarded-Host` is not used, because `McpHttpSecurityMiddleware` doesn't validate it. A trusted `X-Forwarded-Proto` still sets the scheme.
- A missing `Host`, or one that isn't `host[:port]`, keeps the earlier bare-path behavior, so a malformed value can't change where the request is dispatched.

## 0.4.2 - 2026-10-10

Codec plug-in for extra media types (#22). Opt-in: with no codec bound, routes and documents are byte-identical to 0.4.1.

- **`PayloadCodec`** (`mediaType()`, `encode()`, `decode()`) and **`PayloadCodecs`**, a collection that negotiates an `Accept` header. JSON stays the default and wins ties. The bridge ships no codec.
- **`NegotiatePayload`** is added by `Route::operation()` after the gate when a non-empty `PayloadCodecs` is bound. It decodes request bodies in a codec's type where the operation takes JSON or lists that type, and refuses others with 415 (400 when the body does not decode). It re-encodes JSON responses the client prefers in a codec's type, and adds `Vary: Accept`.
- **`OpenApiDocumentBuilder`** takes an optional `PayloadCodecs` and offers each codec's type beside JSON bodies. `extraMediaTypes` keeps working, and `mediaTypesWithoutCodec()` lists declared types nothing serves.
- Declared JSON responses offer the codec types too. A response a codec cannot represent exactly (an integer beyond PHP's range, or an empty or numerically keyed object) stays JSON. Downstream errors render as JSON so they are re-encoded, and validators of the JSON bytes are dropped.
- **`OperationRegistryAssertions::assertMediaTypesHaveCodecs()`** fails on a declared media type with no codec.

## 0.4.1 - 2026-10-10

Lets a spec-first application reproduce a well-formed hand-written OpenAPI document (#23). Every option is opt-in; a document generated with the defaults is byte-identical to 0.4.0.

- **`RestBinding`** gains documentation-only fields:
  - `summary` and `description`, each a string or `false` to omit;
  - `parameters`, an exact, ordered list of component names and inline parameter objects;
  - `requestSchema` and `responseSchema`, for a REST body that differs from the MCP input or output. A declared request body is how a DELETE documents one, and `requestSchema: false` documents none;
  - `responseDescriptions` per success status, and `responses` per status (a component name or a response object);
  - `requestBodyRequired`.
- **`OpenApiSettings`** gains:
  - `parameters` and `responses`, emitted under `components`;
  - `sharedResponses`, added to every operation;
  - `summaries` and `agentExtensions` switches;
  - `apiTokenBearerFormat`, `oauthDescription` and `refreshUrl`.
- Declarations the document could not honour are refused: an uncovered or optional path parameter, an undocumented idempotency header, an unknown component, a reference outside the document, or a body on a GET.
- **`OpenApiDocumentBuilder::encode()`** returns the bytes `write()` saves, and **`OperationRegistryAssertions::assertOpenApiDocumentMatches()`** pins a checked copy to the generated document.

## 0.4.0 - 2026-10-09

- **`OpenApiDocumentBuilder` and `OpenApiSettings`** generate the REST contract from the registry. The document includes:
  - installation URLs from configuration;
  - security alternatives per requirement, with API tokens except on MCP-connection operations;
  - query parameters for read inputs, and request bodies in every configured media type;
  - an `Idempotency-Key` header parameter;
  - `x-` extensions.

  It has `full()` and `filtered()` modes. `differences()` and `write()` let a spec-first application move onto generation once its shipped document matches.
- **`OperationRoutes` / `Route::operation()`** registers routes from REST bindings. **`GateOperation`** answers a withheld operation with its reason: 401 when unauthenticated, otherwise 403 with an `insufficient_scope` challenge. It needs a bound **`PrincipalResolver`**.
- **`OperationRegistryAssertions`** test helpers cover the registry contract, web route classification, the scope inventory and visibility snapshots.

## 0.3.1 - 2026-10-08

From the first spec-first adopter:

- **`Requirement::authenticated()`** needs any authenticated credential and no particular scope, e.g. self-revocation. A `Principal` that also implements `AuthenticatedPrincipal::isAuthenticated()` satisfies it. Any other principal is withheld with the new reason `unauthenticated`, so it fails closed. The registry accepts such an operation, a requirement cannot be both public and authenticated, and the MCP scheme is OAuth with only the connection scopes.
- **`Operation::with(...)`** returns a copy with the named fields replaced, e.g. a REST binding taken from the document. Every other field, including any added later, carries over.
- **`SchemaCatalog::operations()`** lists every documented operation with its method, path, prose and `security` as written. `security` is `[]` when explicitly public and `null` when absent, which `scopesForOperation()` cannot distinguish.

## 0.3.0 - 2026-10-08

- **Capability registry** (`Bherila\McpLaravelBridge\Capabilities`). It lets an application declare
  each agent operation once:
  - `Operation`, with an `Effect`, a `Requirement` (scopes with an All/Any rule, permissions all/any,
    group, nested deployment flags), `WriteSafety`, and REST and MCP bindings;
  - input and output schemas, inline or `SchemaRef` into a shipped OpenAPI document.

  `OperationRegistry` refuses impossible declarations: duplicate ids or MCP names (including legacy
  aliases), an operation with no transport, a non-public operation that requires nothing, and a write
  with no safety policy. It reports open schemas and unknown dependencies for a test to pin.
- **Application adapters:** `Principal`, `DeploymentFlags` (`ConfigDeploymentFlags` with nested
  parents and a first-party bypass hook) and `OperationPolicy`.
- **`Availability`** gives `implemented()` (flags only) and `evaluate()`, which returns available
  operations plus withheld ones with a reason an agent can relay: `deployment_flag`, `missing_scope`,
  `missing_permission`, `group_not_granted`, `policy` or `depends_on`.
- **`OperationToolFactory`** builds MCP tools and `ToolDefinition`s from operations:
  - the reflected handler schema with the declared body merged over it, closed;
  - output from the declaration or the document;
  - annotations from `Effect`;
  - OAuth security schemes from the scope rule.
- **The package boundary changes.** The registry generates surfaces from declarations. Applications
  still own authorization, domain actions, response content, instructions and rate limiting.

## 0.2.1

- Allow and expose the MCP 2026 `Mcp-Name` HTTP header by default so approved
  browser clients can preflight `tools/call` and `resources/read` requests.
- Deduplicate configured CORS method/header lists case-insensitively while
  preserving the first configured spelling.

## 0.2.0

- Add the reusable hardened Laravel MCP HTTP policy, middleware, endpoint, and
  SDK-version-aware transport profile.
- Enforce exact browser Origin and independent service Host allow-lists, reject
  query-string credentials, bound request/non-streaming response envelopes, and
  apply private/no-store response headers consistently.
- Add `McpHttpPolicy::hostFromUrl()` for trusted application/resource URL
  configuration, preserving non-default ports.
- Add a synthetic server and common consumer conformance assertions.
- Add `LocalOnlySchemaValidator`; make original-shape validation and OpenAPI
  packaging reject external schema references without exposing validation data
  to logs.
- Make `CredentialSessionNamespace` fail closed if no bearer/access-token
  identity is available. Authenticated consumers are unchanged; deliberately
  anonymous sessionful endpoints must supply their own isolation strategy.
- Test both official `mcp/sdk` 0.7 and 0.8 lines in CI.

### Upgrade from 0.1.x

Require `bherila/mcp-laravel-bridge:^0.2.0`. Bind one `McpHttpPolicy` and put
`McpHttpSecurityMiddleware` before OAuth/auth middleware. Replace custom edge
`ProtocolVersionMiddleware` construction with
`SdkMiddlewareProfile::forHardenedLaravelEdge()`. Remove duplicate application
Origin/Host logic only after its conformance tests pass. Ensure every call to
`CredentialSessionNamespace::prefix()` occurs after authentication.

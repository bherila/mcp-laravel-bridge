# Selective Code Mode

Keep the tools people use directly. Group related reads when listing every tool would
overwhelm the client. Add scripting only when several reads routinely answer one question.

| Configuration | What the client sees | Runtime |
| --- | --- | --- |
| Existing server, or no selected reads | All regular tools | PHP |
| Selected reads | Direct tools, `search_operations`, `call_operation` | PHP |
| Selected reads and a runner | The same tools plus `execute_code` | PHP and Node.js |

A selected read can appear in both places. Writes, uploads and downloads always stay
individual tools with their own annotations and client approval settings. The application
continues to register prompts and resources separately.

## Register per request

After authentication, use the same principal, availability evaluator and operation factory
as the existing server. Select by operation ID. Clients use the canonical MCP wire name.
The following example assumes the application already has a registry, factory and dispatcher.

```php
use Bherila\McpLaravelBridge\Capabilities\Operation;
use Bherila\McpLaravelBridge\CodeMode\HybridTools;
use Bherila\McpLaravelBridge\CodeMode\QuickJsRunner;
use Bherila\McpLaravelBridge\CodeMode\ReadCatalog;

$catalog = new ReadCatalog(
    availability: fn () => $availability->evaluate($principal),
    dispatch: fn (Operation $op, stdClass $input) =>
        $dispatcher->readAs($principal, $op, $input),
    reads: ['items.list', 'items.get', 'inventory.level'],
    keepDirect: ['items.get'],
    factory: $factory,
);

foreach ($catalog->direct as $operation) {
    // Use the application's existing registration path, including legacy aliases.
    $registerDirect($registry, $operation);
}

$tools = new HybridTools(
    catalog: $catalog,
    securitySchemes: [['type' => 'oauth2', 'scopes' => ['mcp:use']]],
    runner: $allowScripts ? new QuickJsRunner('/usr/bin/node') : null,
);
$tools->register($registry);
```

`readAs` and `$registerDirect` stand for application code. Dispatch through the same
authorized, throttled path as an individual read. Check ownership, field visibility and
per-operation limits there. Return the permitted JSON data. Throw on failure.
To explain a refusal to the client, throw `new ReadFailure('read_failed', 'Not found.')`. Its
detail reaches the client and the script, so include only what this caller may read. Any other
exception reaches them as `read_failed` alone. Never use a
client-supplied route, principal or method. A fresh availability report must reflect changes
to permissions. Do not cache a catalog, registry or dispatcher across callers.

The bridge accepts only selected `Effect::Read` tools present at registration and still
available under the same name and ID at the time of a call. It checks the operation's
input and declared output schemas. Keep one-time links, lease acquisition, exports and
reads with side effects out of the selected list. A read-only annotation is information
for the client. Authorization still runs in the application.

## Client workflow

1. Call `search_operations` with `{"query":"item"}`. Results contain up to 25 names
   and titles. Continue with `offset` set to `next_offset` until it is null.
   Every word in the query must match.
2. Pass `{"name":"list_items"}` to get the description and exact schemas for a match.
3. For one read, call `call_operation` with `{"name":"list_items","input":{}}`.
   The returned data is in `result`. Inputs must be objects.
4. If `execute_code` is listed, send a JavaScript function expression in `code`.
   For example, if the selected reads return an array of items and a count per item,
   the following program returns only the names that need restocking.

```js
() => api.call("list_items", {})
  .filter(item => api.call("inventory_level", {id: item.id}).count === 0)
  .map(item => item.name)
```

`api.call` is synchronous. An async function may await the result. Return a JSON value.
The response includes `result`, the number of attempted `calls` and any `console.log` lines in
`logs`. A failure returns an `error` code. When the cause is known it adds a `detail`, such as
`TypeError: cannot read property 'name' of undefined (line 2)`. Missing and denied
operations both report `unknown_operation`. A script may catch a failed read. The host
stops a run that exhausts its call or aggregate byte budget. No script can submit or
approve a write. Call the individual write tool separately.

## Runtime and rollout

Start with single reads. Enable the runner only for the intended server and callers.
Use a current Node.js 22 or 24 release with `--permission` on a POSIX host with
`proc_open` and writable temporary storage. Supply the absolute executable path.
The package contains the standalone runner and QuickJS WebAssembly. Application
deployments need no package manager or build step for JavaScript.

If the executable or bundle is missing, the script tool is omitted. A failed process at
call time returns an error. Check the actual deployment with `() => 1` and a synthetic
read before exposing it. To roll back scripting, pass `null` and reconnect clients.
To restore the full listing, use `reads: []` or the original registration loop.

Each program gets a fresh QuickJS context in a short-lived Node process. PHP starts
it with an empty environment and a private working directory. The only application
interface in the context is `api.call`. Default limits are 32 KiB of code, 25 attempts,
1 second of guest execution, 10 seconds of wall time, 32 MiB of guest memory, 2 MiB
of read traffic, 16 KiB of console output and 64 KiB of returned JSON. The tool reply limit defaults to 768 KiB
including both copies of the payload. Set it below the HTTP response ceiling.

Set timeouts on the underlying reads. The host checks its wall deadline between calls
and while waiting for the runner. It cannot interrupt a blocking application callback.
Limit concurrent requests and account for Node process memory in addition to guest
memory. Keep source, arguments and results out of request and SDK debug logs. Use
a restricted process account and the host's normal resource controls.

## Maintainers

Rebuild with `cd runner && pnpm install --frozen-lockfile --ignore-scripts && pnpm run build`.
Commit the source, lockfile, bundle and notices together. CI rebuilds the bundle and
runs the SDK and process tests on Node 22 and 24. To include the process tests locally,
run `BRIDGE_TEST_NODE="$(command -v node)" composer test` at the package root.

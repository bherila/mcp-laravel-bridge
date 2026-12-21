<?php

namespace Bherila\McpLaravelBridge\CodeMode;

use Bherila\McpLaravelBridge\Capabilities\AvailabilityReport;
use Bherila\McpLaravelBridge\Capabilities\Effect;
use Bherila\McpLaravelBridge\Capabilities\McpKind;
use Bherila\McpLaravelBridge\Capabilities\Operation;
use Bherila\McpLaravelBridge\Capabilities\OperationToolFactory;
use Bherila\McpLaravelBridge\Mcp\LocalOnlySchemaValidator;
use Closure;
use LogicException;
use stdClass;

/** Request-scoped. Selection uses operation IDs. Clients see only canonical MCP tool names. */
final readonly class ReadCatalog
{
    public const PAGE_SIZE = 25;

    /** @var array<string, string> Wire name to selected operation ID at registration. */
    private array $selected;

    /** @var list<Operation> */
    public array $direct;

    /**
     * @param Closure(): AvailabilityReport $availability Evaluate for the current caller on every call.
     * @param Closure(Operation, stdClass): mixed $dispatch Run the normal authorized, throttled read and return JSON data.
     *     Throw {@see ReadFailure} with a detail to explain a refusal to the client. Other exceptions stay private.
     * @param list<string> $reads Explicitly selected operation IDs.
     * @param list<string> $keepDirect Selected reads to also list individually.
     */
    public function __construct(
        private Closure $availability,
        private Closure $dispatch,
        array $reads,
        array $keepDirect = [],
        private OperationToolFactory $factory = new OperationToolFactory,
        private LocalOnlySchemaValidator $validator = new LocalOnlySchemaValidator,
    ) {
        $selected = $direct = $names = [];
        foreach (($this->availability)()->available as $operation) {
            if ($operation->mcp?->kind !== McpKind::Tool) {
                continue;
            }
            $name = (string) $operation->mcpName();
            foreach ([$name, ...$operation->mcp->legacyAliases] as $wire) {
                if (isset($names[$wire])) {
                    throw new LogicException("Duplicate MCP tool name [{$wire}].");
                }
                $names[$wire] = true;
            }
            if ($operation->effect === Effect::Read && in_array($operation->id, $reads, true)) {
                $selected[$name] = $operation->id;
                if (! in_array($operation->id, $keepDirect, true)) {
                    continue;
                }
            }
            $direct[] = $operation;
        }
        if ($selected !== [] && array_intersect_key($names, array_flip(['search_operations', 'call_operation', 'execute_code']))) {
            throw new LogicException('A tool or alias conflicts with a Code Mode tool.');
        }
        $this->selected = $selected;
        $this->direct = $direct;
    }

    public function hasReads(): bool
    {
        return $this->selected !== [];
    }

    /** @return array{operations: list<array<string, mixed>>, next_offset: ?int} */
    public function search(string $query = '', int $offset = 0, ?string $name = null): array
    {
        $words = preg_split('/\s+/', $query, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $rows = [];
        $matches = 0;
        foreach ($this->current() as $operation) {
            $wire = (string) $operation->mcpName();
            if ($name !== null && $wire !== $name) {
                continue;
            }
            foreach ($words as $word) {
                if (stripos($wire.' '.$operation->id.' '.$operation->title.' '.$operation->description, $word) === false) {
                    continue 2;
                }
            }
            if ($matches++ < $offset) {
                continue;
            }
            if (count($rows) === self::PAGE_SIZE) {
                return ['operations' => $rows, 'next_offset' => $offset + count($rows)];
            }
            $row = ['name' => $wire, 'title' => $operation->title];
            if ($name !== null) {
                $row['description'] = $operation->description;
                $row['inputSchema'] = $this->factory->inputSchema($operation);
                $row['outputSchema'] = $this->factory->outputSchema($operation);
            }
            $rows[] = $row;
        }

        return ['operations' => $rows, 'next_offset' => null];
    }

    /** Re-evaluate access even for consecutive calls from the same script. */
    public function call(string $name, stdClass $input): mixed
    {
        foreach ($this->current() as $operation) {
            if ($operation->mcpName() !== $name) {
                continue;
            }
            $errors = $this->validator->validateAgainstJsonSchema($input, $this->factory->inputSchema($operation));
            if ($errors !== []) {
                throw new ReadFailure('invalid_input', implode(' ', array_map(
                    static fn (array $error): string => trim($error['pointer'].' '.$error['message']),
                    array_slice($errors, 0, 3),
                )));
            }
            $data = ($this->dispatch)($operation, $input);
            // Validate and return the same JSON snapshot, including {} versus [].
            $snapshot = json_decode(json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), false, 512, JSON_THROW_ON_ERROR);
            $schema = $this->factory->outputSchema($operation);
            if ($schema !== null && $this->validator->validateAgainstJsonSchema($snapshot, $schema) !== []) {
                throw new ReadFailure('invalid_output');
            }

            return $snapshot;
        }

        throw new ReadFailure('unknown_operation');
    }

    /** @return iterable<Operation> */
    private function current(): iterable
    {
        foreach (($this->availability)()->available as $operation) {
            if ($operation->mcp?->kind === McpKind::Tool && $operation->effect === Effect::Read
                && ($this->selected[$operation->mcpName()] ?? null) === $operation->id) {
                yield $operation;
            }
        }
    }
}

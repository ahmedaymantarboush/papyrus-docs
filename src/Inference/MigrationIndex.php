<?php

namespace AhmedTarboush\PapyrusDocs\Inference;

use AhmedTarboush\PapyrusDocs\Ast\AstValue;
use AhmedTarboush\PapyrusDocs\Ast\SourceIndex;
use PhpParser\Node;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\NodeFinder;

/**
 * MigrationIndex — column facts read from migrations as AST.
 *
 * Gives the model shape real column types, nullability, enum values and
 * decimal scale instead of guessing from attribute names.
 */
class MigrationIndex
{
    /** @var array<string, array<string, array{type: string, nullable: bool, enum: string[], format: ?string, description: ?string}>>|null */
    protected ?array $columns = null;

    protected NodeFinder $finder;

    public function __construct(protected SourceIndex $index, protected ?string $path = null)
    {
        $this->finder = new NodeFinder();
    }

    /**
     * @return array<string, array<string, array{type: string, nullable: bool, enum: string[], format: ?string, description: ?string}>>
     */
    public function columns(): array
    {
        if ($this->columns !== null) {
            return $this->columns;
        }

        $this->columns = [];

        foreach ($this->migrationFiles() as $file) {
            foreach ($this->index->statements($file) as $stmt) {
                foreach ($this->finder->findInstanceOf([$stmt], StaticCall::class) as $call) {
                    $this->readSchemaCall($call);
                }
            }
        }

        return $this->columns;
    }

    /** @return string[] */
    protected function migrationFiles(): array
    {
        $path = $this->path ?? (function_exists('database_path') ? database_path('migrations') : null);
        if ($path === null || ! is_dir($path)) {
            return [];
        }

        $files = glob($path . '/*.php') ?: [];
        sort($files);

        return $files;
    }

    protected function readSchemaCall(StaticCall $call): void
    {
        if (! $call->name instanceof Node\Identifier || ! in_array($call->name->toString(), ['create', 'table'], true)) {
            return;
        }

        $table = AstValue::arg($call, 0);
        $closure = AstValue::arg($call, 1);
        $tableName = $table !== null ? AstValue::string($table) : null;

        if ($tableName === null || ! $closure instanceof Closure) {
            return;
        }

        // Only the outermost call of a chain defines the column: the inner
        // `$table->text('body')` of `$table->text('body')->nullable()` would
        // otherwise overwrite the modifiers read from the full chain.
        $calls = $this->finder->findInstanceOf($closure->stmts ?? [], MethodCall::class);
        $inner = [];
        foreach ($calls as $columnCall) {
            if ($columnCall->var instanceof MethodCall) {
                $inner[spl_object_id($columnCall->var)] = true;
            }
        }

        foreach ($calls as $columnCall) {
            if (isset($inner[spl_object_id($columnCall)])) {
                continue;
            }

            $this->readColumnCall($tableName, $columnCall);
        }
    }

    protected function readColumnCall(string $table, MethodCall $call): void
    {
        $chain = [];
        $node = $call;

        while ($node instanceof MethodCall && $node->name instanceof Node\Identifier) {
            $chain[] = $node;
            $node = $node->var;
        }

        if (! $node instanceof Variable || $node->name !== 'table') {
            return;
        }

        $chain = array_reverse($chain);
        $base = array_shift($chain);

        $type = strtolower($base->name->toString());
        $known = self::COLUMN_TYPES[$type] ?? null;
        if ($known === null) {
            return;
        }

        $nameArg = AstValue::arg($base, 0);
        $column = $nameArg !== null ? AstValue::string($nameArg) : null;

        if ($column === null) {
            // id(), timestamps() and friends name their own columns.
            $implicit = self::IMPLICIT_NAMES[$type] ?? null;
            if ($implicit === null) {
                return;
            }

            foreach ((array) $implicit as $implicitName) {
                $this->columns[$table][$implicitName] = [
                    'type'        => $known['type'],
                    'nullable'    => $type === 'softDeletes' || $type === 'softDeletesTz',
                    'enum'        => [],
                    'format'      => $known['format'],
                    'description' => null,
                ];
            }

            return;
        }

        $nullable = false;
        $enum = [];
        $description = null;

        foreach ($chain as $modifier) {
            $modifierName = strtolower($modifier->name->toString());
            if ($modifierName === 'nullable') {
                $nullable = true;
            }
            if ($modifierName === 'comment') {
                $comment = AstValue::arg($modifier, 0);
                $description = $comment !== null ? AstValue::string($comment) : null;
            }
        }

        if ($type === 'enum' || $type === 'set') {
            $values = AstValue::arg($base, 1);
            $enum = $values !== null ? (AstValue::array($values) ?? []) : [];
            $enum = array_values(array_map('strval', $enum));
        }

        if (in_array($type, ['decimal', 'unsignedDecimal'], true)) {
            $precision = AstValue::arg($base, 1);
            $scale = AstValue::arg($base, 2);
            $description = 'decimal(' . (($precision ? AstValue::int($precision) : null) ?? 8) . ',' . (($scale ? AstValue::int($scale) : null) ?? 2) . ')';
        }

        $this->columns[$table][$column] = [
            'type'        => $known['type'],
            'nullable'    => $nullable,
            'enum'        => $enum,
            'format'      => $known['format'],
            'description' => $description,
        ];
    }

    /** @var array<string, string|string[]> */
    protected const IMPLICIT_NAMES = [
        'id'              => 'id',
        'increments'      => 'id',
        'bigIncrements'   => 'id',
        'mediumIncrements' => 'id',
        'smallIncrements' => 'id',
        'tinyIncrements'  => 'id',
        'timestamps'      => ['created_at', 'updated_at'],
        'timestampsTz'    => ['created_at', 'updated_at'],
        'softDeletes'     => 'deleted_at',
        'softDeletesTz'   => 'deleted_at',
        'rememberToken'   => 'remember_token',
    ];

    /** @var array<string, array{type: string, format: ?string}> */
    protected const COLUMN_TYPES = [
        'id'                  => ['type' => 'integer', 'format' => null],
        'increments'          => ['type' => 'integer', 'format' => null],
        'mediumIncrements'    => ['type' => 'integer', 'format' => null],
        'smallIncrements'     => ['type' => 'integer', 'format' => null],
        'tinyIncrements'      => ['type' => 'integer', 'format' => null],
        'bigIncrements'       => ['type' => 'integer', 'format' => null],
        'integer'             => ['type' => 'integer', 'format' => null],
        'tinyInteger'         => ['type' => 'integer', 'format' => null],
        'smallInteger'        => ['type' => 'integer', 'format' => null],
        'mediumInteger'       => ['type' => 'integer', 'format' => null],
        'bigInteger'          => ['type' => 'integer', 'format' => null],
        'unsignedInteger'     => ['type' => 'integer', 'format' => null],
        'unsignedTinyInteger' => ['type' => 'integer', 'format' => null],
        'unsignedSmallInteger' => ['type' => 'integer', 'format' => null],
        'unsignedMediumInteger' => ['type' => 'integer', 'format' => null],
        'unsignedBigInteger'  => ['type' => 'integer', 'format' => null],
        'foreignId'           => ['type' => 'integer', 'format' => null],
        'foreignIdFor'        => ['type' => 'integer', 'format' => null],
        'foreignUlid'         => ['type' => 'string', 'format' => null],
        'foreignUuid'         => ['type' => 'string', 'format' => 'uuid'],
        'decimal'             => ['type' => 'number', 'format' => null],
        'unsignedDecimal'     => ['type' => 'number', 'format' => null],
        'float'               => ['type' => 'number', 'format' => null],
        'double'              => ['type' => 'number', 'format' => null],
        'boolean'             => ['type' => 'boolean', 'format' => null],
        'string'              => ['type' => 'string', 'format' => null],
        'char'                => ['type' => 'string', 'format' => null],
        'text'                => ['type' => 'string', 'format' => null],
        'mediumText'          => ['type' => 'string', 'format' => null],
        'longText'            => ['type' => 'string', 'format' => null],
        'enum'                => ['type' => 'string', 'format' => null],
        'set'                 => ['type' => 'string', 'format' => null],
        'uuid'                => ['type' => 'string', 'format' => 'uuid'],
        'ulid'                => ['type' => 'string', 'format' => null],
        'ipAddress'           => ['type' => 'string', 'format' => 'ip'],
        'macAddress'          => ['type' => 'string', 'format' => null],
        'json'                => ['type' => 'object', 'format' => null],
        'jsonb'               => ['type' => 'object', 'format' => null],
        'date'                => ['type' => 'string', 'format' => 'date'],
        'dateTime'            => ['type' => 'string', 'format' => 'date-time'],
        'dateTimeTz'          => ['type' => 'string', 'format' => 'date-time'],
        'time'                => ['type' => 'string', 'format' => 'time'],
        'timeTz'              => ['type' => 'string', 'format' => 'time'],
        'timestamp'           => ['type' => 'string', 'format' => 'date-time'],
        'timestampTz'         => ['type' => 'string', 'format' => 'date-time'],
        'timestamps'          => ['type' => 'string', 'format' => 'date-time'],
        'timestampsTz'        => ['type' => 'string', 'format' => 'date-time'],
        'softDeletes'         => ['type' => 'string', 'format' => 'date-time'],
        'binary'              => ['type' => 'string', 'format' => 'binary'],
        'softDeletesTz'       => ['type' => 'string', 'format' => 'date-time'],
        'rememberToken'       => ['type' => 'string', 'format' => null],
    ];
}

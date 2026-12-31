<?php

declare(strict_types=1);

namespace LaraCare\SchemaVisualizr\Parsers;

use Illuminate\Support\Str;
use LaraCare\SchemaVisualizr\Schema\Catalog;
use PhpParser\Node\Expr\MethodCall;

final class Blueprint
{
    private const TYPES = [
        'char', 'string', 'tinyText', 'text', 'mediumText', 'longText', 'integer', 'tinyInteger',
        'smallInteger', 'mediumInteger', 'bigInteger', 'float', 'double', 'decimal', 'boolean',
        'enum', 'set', 'json', 'jsonb', 'date', 'dateTime', 'dateTimeTz', 'time', 'timeTz',
        'timestamp', 'timestampTz', 'year', 'binary', 'uuid', 'ulid', 'ipAddress', 'macAddress',
        'geometry', 'geography', 'computed', 'vector', 'tsvector',
    ];

    private const INDEXES = ['primary', 'unique', 'index', 'fullText', 'spatialIndex', 'vectorIndex'];

    private const IDS = [
        'id' => 'bigInteger', 'bigIncrements' => 'bigInteger', 'increments' => 'integer',
        'integerIncrements' => 'integer', 'tinyIncrements' => 'tinyInteger',
        'smallIncrements' => 'smallInteger', 'mediumIncrements' => 'mediumInteger',
    ];

    public function __construct(
        private Source $source,
        private Catalog $catalog,
        private array $models,
        private string $table,
        private string $file,
        private int $length,
        private string $morphType,
    ) {}

    public function apply(array $chain, array $vars): void
    {
        $call = array_shift($chain);
        $op = $call->name->name;
        $mods = [];
        if (Source::dynamic($call, $vars)) {
            $this->source->warn($call, 'Dynamic arguments in '.$op.'; blueprint step skipped');

            return;
        }
        foreach ($chain as $step) {
            if (in_array($step->name->name, ['constrained', 'references', 'on', 'nullable', 'after'], true) && Source::dynamic($step, $vars)) {
                $this->source->warn($step, 'Nonliteral '.$step->name->name.' modifier; column skipped');

                return;
            }
            $mods[$step->name->name] = Source::args($step, match ($step->name->name) {
                'constrained' => ['table', 'column', 'indexName'], 'references' => ['column', 'indexName'],
                'on' => ['table'], 'nullable' => ['value'], 'onDelete', 'onUpdate' => ['action'],
                default => ['name'],
            }, $vars);
        }
        $a = Source::args($call, match ($op) {
            'dropColumn' => ['columns'],
            'morphs', 'nullableMorphs', 'uuidMorphs', 'nullableUuidMorphs', 'numericMorphs', 'nullableNumericMorphs', 'ulidMorphs', 'nullableUlidMorphs' => ['name', 'indexName', 'after'],
            'renameColumn', 'renameIndex' => ['from', 'to'],
            'foreignIdFor', 'foreignUlidFor', 'foreignUuidFor', 'dropForeignIdFor', 'dropConstrainedForeignIdFor' => ['model', 'column'],
            'decimal', 'unsignedDecimal' => ['column', 'total', 'places'],
            'string', 'char', 'ulid', 'foreignUlid', 'binary' => ['column', 'length', 'fixed'],
            'enum', 'set' => ['column', 'allowed'],
            'vector' => ['column', 'dimensions'],
            'timestamps', 'timestampsTz', 'datetimes', 'nullableTimestamps', 'nullableTimestampsTz' => ['precision'],
            'softDeletes', 'softDeletesTz', 'softDeletesDatetime', 'timestamp', 'timestampTz', 'time', 'timeTz', 'dateTime', 'dateTimeTz', 'float' => ['column', 'precision'],
            'foreign', 'primary', 'index', 'fullText', 'unique', 'spatialIndex', 'vectorIndex' => ['columns', 'name'],
            'integer', 'tinyInteger', 'smallInteger', 'mediumInteger', 'bigInteger' => ['column', 'autoIncrement', 'unsigned'],
            'dropIndex', 'dropForeign', 'dropPrimary', 'dropUnique', 'dropFullText', 'dropSpatialIndex', 'dropVectorIndex' => ['index'],
            default => ['column', 'indexName', 'after'],
        }, $vars);
        if ($op === 'dropColumn') {
            $a['column'] = is_array($a['columns'] ?? null) ? $a['columns'] : array_values($a);
        }
        if (isset($a['name']) && str_ends_with(strtolower($op), 'morphs')) {
            $a['column'] = $a['name'];
        }
        if (str_starts_with($op, 'drop') || str_starts_with($op, 'rename')) {
            $this->alter($call, $op, $a);

            return;
        }
        if (in_array($op, ['engine', 'charset', 'collation', 'comment', 'temporary', 'innoDb'], true)) {
            return;
        }
        if (in_array($op, self::INDEXES, true) || $op === 'foreign') {
            $cols = Source::identifiers($a['columns'] ?? null);
            if (! $cols) {
                $this->source->warn($call, 'Unresolved '.$op.' columns');
            } elseif ($op === 'foreign') {
                $this->foreign($call, $cols, $mods, null, $a['name'] ?? null);
            } else {
                $this->catalog->index($this->table, $op, $cols, is_string($a['name'] ?? null) ? $a['name'] : null);
            }

            return;
        }
        $model = null;
        if (isset($mods['nullable']) && (isset($mods['constrained']) || isset($mods['references']))) {
            $names = array_keys($mods);
            $key = isset($mods['constrained']) ? 'constrained' : 'references';
            if (array_search('nullable', $names, true) > array_search($key, $names, true)) {
                $this->source->warn($call, 'nullable() should precede '.$key.'()');
                unset($mods['nullable']);
            }
        }
        if (str_ends_with($op, 'For') && str_starts_with($op, 'foreign')) {
            $class = $a['model'] ?? null;
            if (! is_string($class) || ! isset($this->models[$class])) {
                $this->source->warn($call, 'Unknown '.$op.' model');

                return;
            }
            $model = $this->models[$class];
            if (! array_key_exists('column', $a) || ($a['column'] === null && ! Source::dynamic($call, $vars))) {
                $a['column'] = $model['foreign'];
            }
            $op = match ($op) {
                'foreignUuidFor' => 'uuid', 'foreignUlidFor' => 'ulid', default => $model['type'],
            };
        }
        $name = array_key_exists('column', $a) ? $a['column'] : match ($op) {
            'id' => 'id', 'uuid' => 'uuid', 'ulid' => 'ulid',
            'softDeletes', 'softDeletesTz', 'softDeletesDatetime' => 'deleted_at',
            'rememberToken' => 'remember_token', default => null,
        };
        $precision = is_int($a['precision'] ?? null) ? '('.$a['precision'].')' : '';
        if (in_array($op, ['timestamps', 'timestampsTz', 'nullableTimestamps', 'nullableTimestampsTz', 'datetimes'], true)) {
            $type = ($op === 'datetimes' ? 'dateTime' : (str_ends_with($op, 'Tz') ? 'timestampTz' : 'timestamp')).$precision;
            foreach (['created_at', 'updated_at'] as $column) {
                $this->column($call, $column, $type, true);
            }

            return;
        }
        if (! is_string($name) || $name === '') {
            $this->source->warn($call, 'Unresolved column in '.$op);

            return;
        }
        if (str_ends_with(strtolower($op), 'morphs')) {
            $kind = match (true) {
                str_contains(strtolower($op), 'uuid') => 'uuid',
                str_contains(strtolower($op), 'ulid') => 'ulid',
                str_contains(strtolower($op), 'numeric') => 'numeric',
                default => $this->morphType,
            };
            $nullable = str_starts_with($op, 'nullable');
            $this->column($call, $name.'_type', 'string('.$this->length.')', $nullable);
            $this->column($call, $name.'_id', $kind === 'numeric' ? 'bigInteger unsigned' : $kind, $nullable);
            $this->catalog->index($this->table, 'index', [$name.'_type', $name.'_id'], is_string($a['indexName'] ?? null) ? $a['indexName'] : null);

            return;
        }
        $auto = isset(self::IDS[$op]) || isset($mods['autoIncrement']) || ($a['autoIncrement'] ?? false) === true;
        $unsigned = isset(self::IDS[$op]) || isset($mods['unsigned']) || ($a['unsigned'] ?? false) === true || str_starts_with($op, 'unsigned') || $op === 'foreignId';
        $base = self::IDS[$op] ?? match ($op) {
            'foreignId' => 'bigInteger', 'foreignUuid' => 'uuid', 'foreignUlid' => 'ulid',
            'softDeletes', 'softDeletesTz', 'softDeletesDatetime' => match ($op) {
                'softDeletesTz' => 'timestampTz', 'softDeletesDatetime' => 'dateTime', default => 'timestamp',
            },
            'rememberToken' => 'string',
            default => str_starts_with($op, 'unsigned') ? lcfirst(substr($op, 8)) : $op,
        };
        if (! in_array($base, self::TYPES, true)) {
            $this->source->warn($call, 'Unsupported blueprint method '.$op);

            return;
        }
        $type = match ($base) {
            'char', 'string' => $base.'('.($op === 'rememberToken' ? 100 : (is_int($a['length'] ?? null) ? $a['length'] : $this->length)).')',
            'decimal' => 'decimal('.(is_int($a['total'] ?? null) ? $a['total'] : 8).', '.(is_int($a['places'] ?? null) ? $a['places'] : 2).')',
            'binary', 'ulid' => $base.(is_int($a['length'] ?? null) ? '('.$a['length'].')' : ''),
            'vector' => 'vector'.(is_int($a['dimensions'] ?? null) ? '('.$a['dimensions'].')' : ''),
            default => $base.$precision,
        };
        $nullable = str_starts_with($op, 'softDeletes') || $op === 'rememberToken' || isset($mods['nullable']);
        if (($mods['nullable']['value'] ?? true) === false) {
            $nullable = false;
        }
        $values = array_values(array_filter(is_array($a['allowed'] ?? null) ? $a['allowed'] : [], 'is_scalar'));
        $this->column($call, $name, $type.($unsigned ? ' unsigned' : ''), $nullable, $auto, $mods, is_array($values) ? $values : []);
        if (isset($mods['constrained']) || isset($mods['references'])) {
            $this->foreign($call, [$name], $mods, $model);
        }
    }

    private function column(MethodCall $call, string $name, string $type, bool $nullable, bool $auto = false, array $mods = [], array $values = []): void
    {
        $table = &$this->catalog->tables[$this->table];
        $file = $this->file;
        $line = $call->getStartLine();
        $column = compact('name', 'type', 'nullable', 'auto', 'file', 'line', 'values');
        if (isset($table['columns'][$name]) && ! isset($mods['change'])) {
            $this->source->warn($call, 'Repeated column '.$this->table.'.'.$name);
        }
        $table['columns'][$name] = $column;
        $after = $mods['after']['name'] ?? null;
        if (isset($mods['first']) || (is_string($after) && isset($table['columns'][$after]) && $after !== $name)) {
            unset($table['columns'][$name]);
            $offset = isset($mods['first']) ? 0 : array_search($after, array_keys($table['columns']), true) + 1;
            $table['columns'] = array_slice($table['columns'], 0, $offset, true) + [$name => $column]
                + array_slice($table['columns'], $offset, null, true);
        }
        foreach (self::INDEXES as $index) {
            if (($auto && $index === 'primary') || isset($mods[$index])) {
                $indexName = $mods[$index]['name'] ?? null;
                if ($indexName !== false) {
                    $this->catalog->index($this->table, $index, [$name], is_string($indexName) ? $indexName : null);
                }
            }
        }
    }

    private function foreign(MethodCall $call, array $columns, array $mods, ?array $model, mixed $name = null): void
    {
        if (isset($mods['constrained'])) {
            $a = $mods['constrained'];
            $reference = $a['column'] ?? $model['key'] ?? 'id';
            $table = $a['table'] ?? $model['table'] ?? null;
            if ($table === null && is_string($reference) && ! array_key_exists('table', $a)) {
                $table = Str::plural(Str::beforeLast($columns[0], '_'.$reference));
            }
            $references = Source::identifiers($reference);
            $name = $a['indexName'] ?? null;
        } else {
            $table = $mods['on']['table'] ?? null;
            $references = Source::identifiers($mods['references']['column'] ?? null);
            $name ??= $mods['references']['indexName'] ?? null;
        }
        if (! is_string($table) || ! $table || count($references) !== count($columns)) {
            $this->source->warn($call, 'Unresolved foreign key on '.implode(', ', $columns));

            return;
        }
        $actions = ['file' => $this->file, 'line' => $call->getStartLine()];
        foreach (['Delete', 'Update'] as $event) {
            $action = $mods['on'.$event]['action'] ?? null;
            foreach (['cascade' => 'cascade', 'null' => 'set null', 'restrict' => 'restrict', 'noAction' => 'no action'] as $prefix => $value) {
                if (isset($mods[$prefix.'On'.$event])) {
                    $action = $value;
                }
            }
            $actions['on'.$event] = is_string($action) ? strtolower($action) : null;
        }
        $this->catalog->foreign($this->table, $columns, $table, $references, is_string($name) ? $name : null, $actions);
    }

    private function alter(MethodCall $call, string $op, array $a): void
    {
        $table = &$this->catalog->tables[$this->table];
        $from = $a['from'] ?? null;
        $to = $a['to'] ?? null;
        if ($op === 'renameColumn' && is_string($from) && is_string($to) && isset($table['columns'][$from]) && ! isset($table['columns'][$to])) {
            $this->catalog->rename($this->table, $to, $from);

            return;
        }
        if ($op === 'renameIndex' && is_string($from) && is_string($to) && isset($table['indexes'][$from])) {
            $table['indexes'][$to] = $table['indexes'][$from];
            $table['indexes'][$to]['name'] = $to;
            unset($table['indexes'][$from]);

            return;
        }
        $cols = Source::identifiers($a['column'] ?? null);
        if (isset($a['model']) && is_string($a['model']) && ! $cols) {
            $cols = Source::identifiers($this->models[$a['model']]['foreign'] ?? null);
        }
        $cols = match ($op) {
            'dropTimestamps', 'dropTimestampsTz' => ['created_at', 'updated_at'],
            'dropSoftDeletes', 'dropSoftDeletesTz' => $cols ?: ['deleted_at'],
            'dropRememberToken' => ['remember_token'],
            'dropMorphs' => $cols ? [$cols[0].'_type', $cols[0].'_id'] : [],
            default => $cols,
        };
        if ($cols && in_array($op, ['dropColumn', 'dropTimestamps', 'dropTimestampsTz', 'dropSoftDeletes', 'dropSoftDeletesTz', 'dropRememberToken', 'dropMorphs', 'dropConstrainedForeignId', 'dropConstrainedForeignIdFor', 'dropForeignIdFor'], true)) {
            $this->catalog->drop($this->table, $cols);

            return;
        }
        $type = lcfirst(substr($op, 4));
        $index = $a['index'] ?? null;
        if ($type === 'foreign' || in_array($type, self::INDEXES, true)) {
            $list = $type === 'foreign' ? $this->catalog->keys : $table['indexes'];
            foreach ($list as $id => $item) {
                if (($item['from'] ?? $this->table) !== $this->table || ($item['type'] ?? 'foreign') !== $type) {
                    continue;
                }
                if ($item['name'] === $index || $item['columns'] === $index || ($type === 'primary' && $index === null)) {
                    if ($type === 'foreign') {
                        unset($this->catalog->keys[$id]);
                    } else {
                        unset($table['indexes'][$id]);
                    }

                    return;
                }
            }
        }
        $this->source->warn($call, 'Unresolved '.$op.' in '.$this->table);
    }
}

<?php

declare(strict_types=1);

namespace LaraCare\SchemaVisualizr\Schema;

final class Catalog
{
    public array $tables = [];

    public array $keys = [];

    public array $relations = [];

    public function table(string $name, ?string $file = null): void
    {
        $this->tables[$name] ??= [
            'name' => $name, 'columns' => [], 'models' => [], 'indexes' => [], 'migrations' => [],
        ];
        if ($file !== null && ! in_array($file, $this->tables[$name]['migrations'], true)) {
            $this->tables[$name]['migrations'][] = $file;
        }
    }

    public function rename(string $from, string $to, ?string $column = null): void
    {
        if ($column === null) {
            $table = $this->tables[$from];
            unset($this->tables[$from]);
            $table['name'] = $to;
            $this->tables[$to] = $table;
        } else {
            $table = &$this->tables[$from];
            $columns = [];
            foreach ($table['columns'] as $name => $data) {
                if ($name === $column) {
                    $data['name'] = $to;
                }
                $columns[$data['name']] = $data;
            }
            $table['columns'] = $columns;
            foreach ($table['indexes'] as &$index) {
                $index['columns'] = self::replace($index['columns'], $column, $to);
            }
        }
        foreach ($this->keys as &$key) {
            foreach (['from' => 'columns', 'to' => 'references'] as $side => $field) {
                if ($key[$side] === $from) {
                    if ($column === null) {
                        $key[$side] = $to;
                    } else {
                        $key[$field] = self::replace($key[$field], $column, $to);
                    }
                }
            }
        }
    }

    private static function replace(array $names, string $from, string $to): array
    {
        return array_map(fn ($name) => $name === $from ? $to : $name, $names);
    }

    public function drop(string $table, array $columns = []): void
    {
        if (! $columns) {
            unset($this->tables[$table]);
        } else {
            $t = &$this->tables[$table];
            foreach ($columns as $name) {
                unset($t['columns'][$name]);
            }
            $t['indexes'] = array_filter($t['indexes'], fn ($i) => ! array_intersect($columns, $i['columns']));
        }
        $this->keys = array_filter($this->keys, fn ($key) => ! ($key['from'] === $table && (! $columns || array_intersect($key['columns'], $columns)))
            && ! ($key['to'] === $table && (! $columns || array_intersect($key['references'], $columns)))
        );
    }

    public function index(string $table, string $type, array $columns, ?string $name = null): void
    {
        $name ??= strtolower($table.'_'.implode('_', $columns).'_'.$type);
        $this->tables[$table]['indexes'][$name] = compact('name', 'columns', 'type');
    }

    public function foreign(string $from, array $columns, string $to, array $references, ?string $name, array $actions): void
    {
        $name ??= strtolower($from.'_'.implode('_', $columns).'_foreign');
        $this->keys[$from."\0".$name] = compact('from', 'to', 'columns', 'references', 'name') + $actions;
    }
}

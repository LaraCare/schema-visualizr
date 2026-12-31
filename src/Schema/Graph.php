<?php

declare(strict_types=1);

namespace LaraCare\SchemaVisualizr\Schema;

/** Merge evidence, without creating columns or database constraints from model metadata. */
final class Graph
{
    private array $edges = [];

    private array $warnings = [];

    public function build(Catalog $catalog, array $warnings, array $exclude = []): array
    {
        $this->edges = [];
        $this->warnings = $warnings;
        $tables = $catalog->tables;
        foreach ($exclude as $name) {
            unset($tables[$name]);
        }
        ksort($tables, SORT_STRING);
        foreach ($tables as $name => &$table) {
            foreach ($table['columns'] as &$col) {
                $col['primary'] = $col['unique'] = $col['foreign'] = $col['indexed'] = false;
            }
            unset($col);
            foreach ($table['indexes'] as $idx) {
                foreach ($idx['columns'] as $col) {
                    if (! isset($table['columns'][$col])) {
                        $this->warnings[] = $name.': missing index column '.$col;

                        continue;
                    }
                    $table['columns'][$col]['indexed'] = true;
                    if ($idx['type'] === 'primary') {
                        $table['columns'][$col]['primary'] = true;
                    }
                    if ($idx['type'] === 'unique' && count($idx['columns']) === 1) {
                        $table['columns'][$col]['unique'] = true;
                    }
                }
            }
            $table['indexes'] = array_values($table['indexes']);
        }
        unset($table);
        foreach ($catalog->keys as $key) {
            $from = $key['from'];
            $to = $key['to'];
            if (in_array($from, $exclude, true) || in_array($to, $exclude, true)) {
                continue;
            }
            foreach ($key['columns'] as $col) {
                if (isset($tables[$from]['columns'][$col])) {
                    $tables[$from]['columns'][$col]['foreign'] = true;
                }
            }
            $key['kind'] = 'foreign';
            $key['relations'] = [];
            $key['cardinality'] = $this->unique($tables[$from], $key['columns']) ? '1:1' : 'N:1';
            $this->add($tables, $key);
        }
        foreach ($catalog->relations as $relation) {
            if (! in_array($relation['from'], $exclude, true) && ! in_array($relation['to'], $exclude, true) && ! in_array($relation['pivot'], $exclude, true)) {
                $this->link($tables, $relation);
            }
        }
        foreach ($tables as $name => &$table) {
            if (! $table['migrations'] && $table['models']) {
                $this->warnings[] = $name.': model found without a matching migration';
            }
            $table['columns'] = array_values($table['columns']);
            $table['relations'] = array_values(array_filter($catalog->relations, fn ($r) => $r['from'] === $name && ! in_array($r['to'], $exclude, true) && ! in_array($r['pivot'], $exclude, true)));
        }
        unset($table);
        $edges = array_values($this->edges);

        return ['version' => 2, 'tables' => array_values($tables), 'edges' => $edges, 'warnings' => array_values(array_unique($this->warnings))];
    }

    private function unique(array $table, array $columns): bool
    {
        foreach ($table['indexes'] as $index) {
            if (in_array($index['type'], ['unique', 'primary'], true) && ! array_diff($index['columns'], $columns)) {
                return true;
            }
        }

        return false;
    }

    private function link(array $tables, array $r): void
    {
        $from = $r['from'];
        $to = $r['to'];
        if ($to === null) {
            return; // morphTo has no fixed target. Keep it in the model inspector.
        }
        $col = $r['column'];
        $ref = $r['reference'];
        if (in_array($r['type'], ['belongsToMany', 'morphToMany', 'morphedByMany'], true)) {
            if (isset($tables[$r['pivot']])) {
                $this->logical($tables, $r, $r['pivot'], $from, $r['pivotFrom'], $col);
                $this->logical($tables, $r, $r['pivot'], $to, $r['pivotTo'], $ref);

                return;
            }
            $this->warnings[] = $r['class'].'::'.$r['method'].' — pivot '.$r['pivot'].' not found';
            $this->logical($tables, $r, $from, $to, $col, $ref, 'N:N');
        } elseif (str_ends_with($r['type'], 'Through')) {
            $this->logical($tables, $r, $from, $to, null, null, $r['type'] === 'hasOneThrough' ? '1:1' : '1:N');
        } elseif ($r['type'] === 'belongsTo') {
            $this->logical($tables, $r, $from, $to, $col, $ref);
        } else {
            $this->logical($tables, $r, $to, $from, $col, $ref, in_array($r['type'], ['hasOne', 'morphOne'], true) ? '1:1' : 'N:1');
        }
    }

    private function logical(array $tables, array $r, string $from, string $to, ?string $col, ?string $ref, string $cardinality = 'N:1'): void
    {
        $columns = $col !== null ? [$col] : [];
        $references = $ref !== null ? [$ref] : [];
        $edge = compact('from', 'to', 'columns', 'references', 'cardinality') + [
            'kind' => 'eloquent', 'name' => null, 'relations' => [$r],
            'file' => $r['file'], 'line' => $r['line'], 'onDelete' => null, 'onUpdate' => null,
        ];
        $this->add($tables, $edge);
    }

    private function add(array $tables, array $edge): void
    {
        $from = $edge['from'];
        $to = $edge['to'];
        $id = serialize([$from, $edge['columns'], $to, $edge['references']]);
        if ($edge['cardinality'] === 'N:N') {
            $id = serialize([min($from, $to), max($from, $to), $edge['relations'][0]['pivot']]);
        }
        if (! isset($tables[$from], $tables[$to])) {
            $this->warnings[] = "$from → $to: table not found";

            return;
        }
        if (isset($this->edges[$id])) {
            $this->edges[$id]['relations'] = array_merge($this->edges[$id]['relations'], $edge['relations']);
            if ($this->edges[$id]['kind'] === 'eloquent' && $edge['cardinality'] === '1:1') {
                $this->edges[$id]['cardinality'] = '1:1';
            }

            return;
        }
        $edge['resolved'] = true;
        foreach (['columns' => $from, 'references' => $to] as $field => $table) {
            foreach ($edge[$field] as $col) {
                if (! isset($tables[$table]['columns'][$col])) {
                    $this->warnings[] = "$table.$col: referenced column not found";
                    $edge['resolved'] = false;
                }
            }
        }
        $this->edges[$id] = $edge;
    }
}

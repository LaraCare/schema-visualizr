<?php

declare(strict_types=1);

namespace LaraCare\SchemaVisualizr\Parsers;

use Illuminate\Support\Str;
use LaraCare\SchemaVisualizr\Schema\Catalog;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

final class ModelParser
{
    private array $models = [];

    private array $classes = [];

    public function __construct(private Source $source) {}

    public function discover(array $paths): array
    {
        foreach ($this->source->files($paths) as $file => $ast) {
            foreach ($this->source->finder->findInstanceOf($ast, Stmt\Class_::class) as $class) {
                if (! $class->name || ! $class->extends) {
                    continue;
                }
                $name = $class->namespacedName->toString();
                $this->classes[$name] = [$class, $file];
            }
        }
        foreach ($this->classes as $name => [$class]) {
            if (! $class->isAbstract()) {
                $this->describe($name);
            }
        }

        return $this->models;
    }

    private function describe(string $name, array $visited = []): ?array
    {
        if (isset($this->models[$name]) || isset($visited[$name]) || ! isset($this->classes[$name])) {
            return $this->models[$name] ?? null;
        }
        [$class, $file] = $this->classes[$name];
        $base = $class->extends->toString();
        $visited[$name] = true;
        $parent = $this->describe($base, $visited);
        if (! $parent && ! in_array($base, [
            'Illuminate\Database\Eloquent\Model', 'Illuminate\Foundation\Auth\User',
            'Illuminate\Database\Eloquent\Relations\Pivot', 'Illuminate\Database\Eloquent\Relations\MorphPivot',
        ], true)) {
            return null;
        }
        $properties = $parent['properties'] ?? [];
        $traits = $parent['traits'] ?? [];
        foreach ($class->getTraitUses() as $use) {
            foreach ($use->traits as $trait) {
                $traits[] = $trait->getLast();
            }
        }
        foreach ($class->getProperties() as $property) {
            foreach ($property->props as $p) {
                $key = $p->name->name;
                if (in_array($key, ['table', 'primaryKey', 'keyType', 'connection'], true)) {
                    $properties[$key] = Source::value($p->default);
                    if (! is_string($properties[$key]) || $properties[$key] === '') {
                        unset($properties[$key]);
                        $this->source->warnings[] = $file.':'.$p->getStartLine().' — dynamic $'.$key;
                    }
                }
            }
        }
        foreach (['getTable', 'getKeyName', 'getKeyType', 'getForeignKey'] as $override) {
            if ($class->getMethod($override)) {
                $this->source->warnings[] = $file.': custom '.$override.'() may change inferred metadata';
            }
        }
        $short = class_basename($name);
        $table = $properties['table'] ?? Str::snake(Str::pluralStudly($short));
        $key = $properties['primaryKey'] ?? 'id';
        $type = in_array('HasUlids', $traits, true) ? 'ulid' : (
            in_array('HasUuids', $traits, true) || ($properties['keyType'] ?? 'int') === 'string' ? 'uuid' : 'unsignedBigInteger'
        );
        $foreign = Str::snake($short).'_'.$key;

        return $this->models[$name] = compact('name', 'short', 'table', 'key', 'type', 'foreign', 'file', 'properties', 'traits');
    }

    public function attach(Catalog $catalog): void
    {
        ksort($this->models);
        foreach ($this->models as $name => $model) {
            [$class, $file] = $this->classes[$name];
            if ($class->isAbstract()) {
                continue;
            }
            $table = $model['table'];
            $catalog->table($table);
            $catalog->tables[$table]['models'][] = [
                'class' => $name, 'file' => $file, 'key' => $model['key'], 'connection' => $model['properties']['connection'] ?? null,
            ];
            foreach ($class->getMethods() as $method) {
                if ($method->isStatic() || $method->isPrivate()) {
                    continue;
                }
                foreach ($method->stmts ?? [] as $stmt) {
                    if ($stmt instanceof Stmt\Return_ && $stmt->expr instanceof Expr\MethodCall) {
                        $this->relation($catalog, $model, $method->name->name, $stmt->expr);
                    }
                }
            }
        }
    }

    private function relation(Catalog $catalog, array $model, string $method, Expr\MethodCall $expr): void
    {
        [$root, $chain] = Source::chain($expr);
        if (! $root instanceof Expr\Variable || $root->name !== 'this' || ! $chain) {
            return;
        }
        $call = $chain[0];
        $type = $call->name->name;
        $from = $model['table'];
        $class = $model['name'];
        $line = $call->getStartLine();
        $file = $model['file'];
        $to = $pivot = $column = $reference = $pivotFrom = $pivotTo = $morph = null;
        $args = match ($type) {
            'belongsTo' => ['related', 'foreignKey', 'ownerKey'],
            'hasOne', 'hasMany' => ['related', 'foreignKey', 'localKey'],
            'belongsToMany' => ['related', 'table', 'foreignPivotKey', 'relatedPivotKey', 'parentKey', 'relatedKey'],
            'morphOne', 'morphMany' => ['related', 'name', 'type', 'id', 'localKey'],
            'morphTo' => ['name', 'type', 'id', 'ownerKey'],
            'morphToMany', 'morphedByMany' => ['related', 'name', 'table', 'foreignPivotKey', 'relatedPivotKey', 'parentKey', 'relatedKey'],
            'hasOneThrough', 'hasManyThrough' => ['related', 'through', 'firstKey', 'secondKey', 'localKey', 'secondLocalKey'],
            default => null,
        };
        if (! $args) {
            return;
        }
        if (Source::dynamic($call)) {
            $this->source->warnings[] = "$file:$line — dynamic arguments for $method";

            return;
        }
        $a = Source::args($call, $args);
        foreach ($a as $arg) {
            if (! is_string($arg) && $arg !== null) {
                $this->source->warnings[] = "$file:$line — unsupported argument for $method";

                return;
            }
        }
        if ($type === 'morphTo') {
            $morph = $a['name'] ?? Str::snake($method);
            $column = $a['id'] ?? $morph.'_id';
            $reference = $a['ownerKey'] ?? null;
        } else {
            $related = $a['related'] ?? null;
            if (! $related) {
                $this->source->warnings[] = "$file:$line — dynamic target for $method";

                return;
            }
            if (in_array($related, ['static', 'self'], true)) {
                $related = $class;
            }
            if (! isset($this->models[$related])) {
                $this->source->warnings[] = "$file:$line — $related not found in model paths; using conventions";
            }
            $target = $this->models[$related] ?? [
                'table' => Str::snake(Str::pluralStudly(class_basename($related))),
                'key' => 'id', 'foreign' => Str::snake(class_basename($related)).'_id',
            ];
            $to = $target['table'];
            if ($type === 'belongsTo') {
                $column = $a['foreignKey'] ?? Str::snake($method).'_'.$target['key'];
                $reference = $a['ownerKey'] ?? $target['key'];
            } elseif (in_array($type, ['hasMany', 'hasOne'], true)) {
                $column = $a['foreignKey'] ?? $model['foreign'];
                $reference = $a['localKey'] ?? $model['key'];
            } elseif (in_array($type, ['morphOne', 'morphMany'], true)) {
                $morph = $a['name'] ?? null;
                $column = $a['id'] ?? ($morph ? $morph.'_id' : null);
                $reference = $a['localKey'] ?? $model['key'];
            } elseif (str_ends_with($type, 'Through')) {
                $pivot = $this->models[$a['through'] ?? '']['table'] ?? null;
            } else {
                $morph = $a['name'] ?? null;
                $names = [Str::snake($model['short']), Str::snake(class_basename($related))];
                sort($names);
                $pivot = $a['table'] ?? ($morph ? Str::plural($morph) : implode('_', $names));
                $pivot = $this->models[$pivot]['table'] ?? $pivot;
                $pivotFrom = $a['foreignPivotKey'] ?? ($morph && $type === 'morphToMany' ? $morph.'_id' : $model['foreign']);
                $pivotTo = $a['relatedPivotKey'] ?? ($morph && $type === 'morphedByMany' ? $morph.'_id' : $target['foreign']);
                $column = $a['parentKey'] ?? $model['key'];
                $reference = $a['relatedKey'] ?? $target['key'];
            }
        }
        $morphType = $morph ? ($a['type'] ?? $morph.'_type') : null;
        $catalog->relations[] = compact('from', 'to', 'class', 'method', 'type', 'column', 'reference', 'pivot', 'pivotFrom', 'pivotTo', 'morph', 'morphType', 'file', 'line');
    }
}

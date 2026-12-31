<?php

declare(strict_types=1);

namespace LaraCare\SchemaVisualizr\Parsers;

use LaraCare\SchemaVisualizr\Schema\Catalog;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;

final class MigrationParser
{
    public function __construct(
        private Source $source,
        private Catalog $catalog,
        private array $models,
        private int $length = 255,
        private string $morphType = 'numeric',
    ) {}

    public function parse(array $paths): void
    {
        foreach ($this->source->files($paths, true) as $file => $ast) {
            foreach ($this->source->finder->findInstanceOf($ast, Stmt\Class_::class) as $class) {
                $up = $class->getMethod('up');
                if (! $up) {
                    continue;
                }
                if ($class->getProperty('connection')) {
                    $this->source->warn($class, 'Migration has a custom connection; check the selected paths');
                }
                $vars = [];
                foreach ($up->stmts ?? [] as $stmt) {
                    $expr = $stmt instanceof Stmt\Expression ? $stmt->expr : null;
                    if ($expr instanceof Expr\Assign && $expr->var instanceof Expr\Variable && is_string($expr->var->name)) {
                        $vars[$expr->var->name] = Source::value($expr->expr, $vars);
                    } elseif ($expr instanceof Expr\CallLike) {
                        $this->schema($expr, $file, $vars);
                    } elseif ($stmt instanceof Stmt\If_ || $stmt instanceof Stmt\Foreach_ || $stmt instanceof Stmt\For_ || $stmt instanceof Stmt\While_ || $stmt instanceof Stmt\Switch_ || $stmt instanceof Stmt\TryCatch) {
                        $this->source->warn($stmt, 'Conditional or repeated migration steps need manual review');
                    }
                }
            }
        }
    }

    private function schema(Expr\CallLike $call, string $file, array $vars): void
    {
        $root = $call instanceof Expr\MethodCall ? $call->var : $call;
        if (! $root instanceof Expr\StaticCall || ! $root->class instanceof Name || ! $call->name instanceof Identifier) {
            $this->source->warn($call, 'Migration helper or dynamic call not interpreted');

            return;
        }
        $class = $root->class->toString();
        if ($class === 'Illuminate\Support\Facades\DB' || $class === 'DB') {
            $this->source->warn($call, 'Database call not interpreted');

            return;
        }
        if (! in_array($class, ['Illuminate\Support\Facades\Schema', 'Schema'], true)) {
            $this->source->warn($call, 'Migration helper not interpreted');

            return;
        }
        if ($root !== $call) {
            $this->source->warn($call, 'Connection-specific schema step skipped; scan one connection at a time');

            return;
        }
        $op = $call->name->name;
        if (! in_array($op, ['create', 'table', 'rename', 'drop', 'dropIfExists'], true)) {
            if (! in_array($op, ['enableForeignKeyConstraints', 'disableForeignKeyConstraints'], true)) {
                $this->source->warn($call, 'Unsupported Schema::'.$op);
            }

            return;
        }
        $args = Source::args($call, $op === 'rename' ? ['from', 'to'] : ['table', 'callback'], $vars);
        $table = $args['table'] ?? $args['from'] ?? null;
        if (! is_string($table) || $table === '') {
            $this->source->warn($call, 'Dynamic table name skipped');

            return;
        }
        if ($op === 'rename') {
            $to = $args['to'] ?? null;
            if (! is_string($to) || ! isset($this->catalog->tables[$table]) || isset($this->catalog->tables[$to])) {
                $this->source->warn($call, 'Unresolved table rename');

                return;
            }
            $this->catalog->rename($table, $to);
            $this->catalog->table($to, $file);

            return;
        }
        if ($op === 'drop' || $op === 'dropIfExists') {
            $this->catalog->drop($table);

            return;
        }
        if ($op === 'create' && isset($this->catalog->tables[$table])) {
            $this->source->warn($call, 'Duplicate creation of '.$table);

            return;
        }
        if ($op === 'table' && ! isset($this->catalog->tables[$table])) {
            $this->source->warn($call, 'Missing base migration for '.$table);
        }
        $this->catalog->table($table, $file);
        $callback = null;
        foreach ($call->getRawArgs() as $arg) {
            if ($arg instanceof Arg && ($arg->value instanceof Expr\Closure || $arg->value instanceof Expr\ArrowFunction)) {
                $callback = $arg->value;
            }
        }
        $var = $callback->params[0]->var ?? null;
        if (! $var instanceof Expr\Variable || ! is_string($var->name)) {
            $this->source->warn($call, 'Unresolved blueprint callback');

            return;
        }
        if ($callback instanceof Expr\Closure) {
            $vars = array_intersect_key($vars, array_flip(array_map(fn ($use) => $use->var->name, $callback->uses)));
        }
        $steps = $callback instanceof Expr\ArrowFunction ? [new Stmt\Expression($callback->expr)] : $callback->stmts;
        $blueprint = new Blueprint($this->source, $this->catalog, $this->models, $table, $file, $this->length, $this->morphType);
        foreach ($steps as $stmt) {
            $expr = $stmt instanceof Stmt\Expression || $stmt instanceof Stmt\Return_ ? $stmt->expr : null;
            if ($expr instanceof Expr\Assign && $expr->var instanceof Expr\Variable && is_string($expr->var->name)) {
                $vars[$expr->var->name] = Source::value($expr->expr, $vars);
                $expr = $expr->expr;
            }
            if ($expr instanceof Expr\MethodCall) {
                [$base, $calls] = Source::chain($expr);
                if ($base instanceof Expr\Variable && $base->name === $var->name && $calls) {
                    $blueprint->apply($calls, $vars);

                    continue;
                }
            }
            if (! $expr instanceof Scalar && ! $expr instanceof Expr\Array_) {
                $this->source->warn($stmt, 'Dynamic blueprint step skipped');
            }
        }
    }
}

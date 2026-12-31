<?php

declare(strict_types=1);

namespace LaraCare\SchemaVisualizr\Parsers;

use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;

final class Source
{
    public readonly NodeFinder $finder;

    private readonly Parser $parser;

    public array $warnings = [];

    private string $file = '';

    public function __construct()
    {
        $this->finder = new NodeFinder;
        $this->parser = (new ParserFactory)->createForNewestSupportedVersion();
    }

    /** Read only PHP files, in migration order. Do not follow links or execute code. */
    public function files(array $paths, bool $migrations = false): iterable
    {
        $files = [];
        foreach ($paths as $path) {
            if (! is_dir($path)) {
                $this->warnings[] = 'Missing directory: '.basename($path);

                continue;
            }
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(
                $path, \FilesystemIterator::SKIP_DOTS
            ));
            foreach ($iterator as $file) {
                if ($file->isFile() && ! $file->isLink() && $file->getExtension() === 'php') {
                    $files[$file->getRealPath()] = $file->getFilename();
                }
            }
        }
        if ($migrations) {
            asort($files, SORT_STRING);
        } else {
            ksort($files, SORT_STRING);
        }
        foreach ($files as $path => $file) {
            $this->file = $file;
            $text = file_get_contents($path);
            if ($text === false) {
                $this->warnings[] = $this->file.': cannot read file';

                continue;
            }
            try {
                $nodes = $this->parser->parse($text) ?? [];
                $nodes = (new NodeTraverser(new NameResolver))->traverse($nodes);
            } catch (Error $e) {
                $this->warnings[] = $this->file.': PHP parse error on line '.$e->getStartLine();

                continue;
            }
            yield $this->file => $nodes;
        }
    }

    public function warn(Node $node, string $message): void
    {
        $this->warnings[] = $this->file.':'.$node->getStartLine().' — '.$message;
    }

    public static function value(?Node $node, array $vars = []): mixed
    {
        if ($node instanceof Scalar\String_ || $node instanceof Scalar\Int_ || $node instanceof Scalar\Float_) {
            return $node->value;
        }
        if ($node instanceof Expr\Variable && is_string($node->name)) {
            return $vars[$node->name] ?? null;
        }
        if ($node instanceof Expr\ClassConstFetch && $node->class instanceof Name
            && $node->name instanceof Node\Identifier && strtolower($node->name->name) === 'class') {
            return $node->class->toString();
        }
        if ($node instanceof Expr\ConstFetch) {
            return match (strtolower($node->name->toString())) {
                'true' => true, 'false' => false, default => null,
            };
        }
        if ($node instanceof Expr\UnaryMinus && $node->expr instanceof Scalar\Int_) {
            return -$node->expr->value;
        }
        if ($node instanceof Expr\Array_) {
            $values = [];
            foreach ($node->items as $item) {
                $v = self::value($item?->value, $vars);
                if ($v === null || $item->unpack) {
                    return null;
                }
                $values[] = $v;
            }

            return $values;
        }
        if ($node instanceof Expr\BinaryOp\Concat) {
            $a = self::value($node->left, $vars);
            $b = self::value($node->right, $vars);

            return is_string($a) && is_string($b) ? $a.$b : null;
        }

        return null;
    }

    /** Preserve named arguments; distinguish omitted arguments from dynamic expressions. */
    public static function args(Expr\CallLike $call, array $names, array $vars = []): array
    {
        $out = [];
        foreach ($call->getRawArgs() as $i => $arg) {
            if ($arg instanceof Node\Arg && ! $arg->unpack) {
                $out[$arg->name?->name ?? $names[$i] ?? $i] = self::value($arg->value, $vars);
            }
        }

        return $out;
    }

    public static function dynamic(Expr\CallLike $call, array $vars = []): bool
    {
        foreach ($call->getRawArgs() as $arg) {
            if (! $arg instanceof Node\Arg || $arg->unpack) {
                return true;
            }
            if (self::value($arg->value, $vars) === null && ! ($arg->value instanceof Expr\ConstFetch && strtolower($arg->value->name->toString()) === 'null')) {
                return true;
            }
        }

        return false;
    }

    public static function chain(Expr $expr): array
    {
        $calls = [];
        while ($expr instanceof Expr\MethodCall && $expr->name instanceof Node\Identifier) {
            $calls[] = $expr;
            $expr = $expr->var;
        }

        return [$expr, array_reverse($calls)];
    }

    public static function identifiers(mixed $value): array
    {
        if (is_string($value)) {
            $value = [$value];
        }
        if (! is_array($value) || ! $value) {
            return [];
        }
        foreach ($value as $part) {
            if (! is_string($part) || $part === '') {
                return [];
            }
        }

        return $value;
    }
}

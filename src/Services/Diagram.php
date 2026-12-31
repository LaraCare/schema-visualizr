<?php

declare(strict_types=1);

namespace LaraCare\SchemaVisualizr\Services;

use Illuminate\Database\Schema\Builder;

final class Diagram
{
    public function __construct(private readonly Analyzer $analyzer = new Analyzer) {}

    public function schema(): array
    {
        $config = config('schema-visualizr');

        return $this->analyzer->analyze(
            $config['migrations'], $config['models'], $config['exclude'],
            Builder::$defaultStringLength, Builder::$defaultMorphKeyType,
        );
    }

    public function generate(string $format = 'mermaid'): string
    {
        return (new Renderer)->render($this->schema(), $format, config('app.name', 'Laravel'));
    }
}

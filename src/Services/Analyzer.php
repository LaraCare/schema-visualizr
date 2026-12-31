<?php

declare(strict_types=1);

namespace LaraCare\SchemaVisualizr\Services;

use LaraCare\SchemaVisualizr\Parsers\MigrationParser;
use LaraCare\SchemaVisualizr\Parsers\ModelParser;
use LaraCare\SchemaVisualizr\Parsers\Source;
use LaraCare\SchemaVisualizr\Schema\Catalog;
use LaraCare\SchemaVisualizr\Schema\Graph;

final class Analyzer
{
    public function analyze(array $migrations, array $models, array $exclude = [], int $length = 255, string $morphType = 'numeric'): array
    {
        $source = new Source;
        $catalog = new Catalog;
        $parser = new ModelParser($source);
        $metadata = $parser->discover($models);
        (new MigrationParser($source, $catalog, $metadata, $length, $morphType))->parse($migrations);
        $parser->attach($catalog);

        return (new Graph)->build($catalog, $source->warnings, $exclude);
    }
}

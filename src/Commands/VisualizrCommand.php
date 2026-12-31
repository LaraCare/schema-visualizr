<?php

declare(strict_types=1);

namespace LaraCare\SchemaVisualizr\Commands;

use Illuminate\Console\Command;
use LaraCare\SchemaVisualizr\Services\Diagram;
use LaraCare\SchemaVisualizr\Services\Renderer;

final class VisualizrCommand extends Command
{
    protected $signature = 'visualizr:generate
        {--format=html : html, json or mermaid}
        {--output= : Destination file (relative to the project root or absolute)}
        {--force : Replace an existing export}
        {--strict : Fail if the scanner reports any warnings}';

    protected $description = 'Analyze Laravel migrations and Eloquent models without executing them';

    public function handle(Diagram $diagram, Renderer $renderer): int
    {
        $format = $this->option('format');
        $ext = ['html' => 'html', 'mermaid' => 'mmd', 'json' => 'json'][$format] ?? null;
        if (! $ext) {
            $this->error('Choose html, json or mermaid.');

            return self::INVALID;
        }
        $schema = $diagram->schema();
        foreach ($schema['warnings'] as $warning) {
            $this->warn(strip_tags($warning));
        }
        if (! $schema['tables'] || ($this->option('strict') && $schema['warnings'])) {
            $this->error('No export written. Check your scan paths and warnings.');

            return self::FAILURE;
        }
        $path = $this->option('output') ?: storage_path('app/schema-visualizr/schema.'.$ext);
        if (! str_starts_with($path, DIRECTORY_SEPARATOR) && ! preg_match('~^[A-Za-z]:[\\\\/]~', $path)) {
            $path = base_path($path);
        }
        $dir = dirname($path);
        if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) {
            $this->error('Cannot create the output directory.');

            return self::FAILURE;
        }
        if (is_link($path) || (file_exists($path) && (! $this->option('force') || ! is_file($path)))) {
            $this->error('Output already exists. Use --force to replace a regular file.');

            return self::FAILURE;
        }
        $data = $renderer->render($schema, $format, config('app.name', 'Laravel'));
        $tmp = tempnam($dir, '.schema-');
        if ($tmp === false) {
            return self::FAILURE;
        }
        try {
            if (file_put_contents($tmp, $data) !== strlen($data) || ! rename($tmp, $path)) {
                $this->error('Could not write the export.');

                return self::FAILURE;
            }
        } finally {
            if (is_file($tmp)) {
                unlink($tmp);
            }
        }
        $this->info(sprintf('%d tables, %d links, %d warnings → %s', count($schema['tables']), count($schema['edges']), count($schema['warnings']), $path));

        return self::SUCCESS;
    }
}

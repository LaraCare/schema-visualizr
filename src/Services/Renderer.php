<?php

declare(strict_types=1);

namespace LaraCare\SchemaVisualizr\Services;

final class Renderer
{
    public function render(array $schema, string $format, string $name = 'Laravel'): string
    {
        return match ($format) {
            'html' => $this->html($schema, $name),
            'json' => json_encode($schema, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n",
            'mermaid' => $this->mermaid($schema),
            default => throw new \InvalidArgumentException('Expected html, json or mermaid.'),
        };
    }

    private function html(array $schema, string $name): string
    {
        $dir = __DIR__.'/../../resources/';
        $json = json_encode(['title' => $name, 'schema' => $schema], JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        return strtr(file_get_contents($dir.'viewer.html'), [
            '/*SCHEMA_DATA*/' => $json,
            '/*VIEWER_CSS*/' => file_get_contents($dir.'viewer.css'),
            '/*VIEWER_JS*/' => file_get_contents($dir.'viewer.js'),
        ]);
    }

    private function mermaid(array $schema): string
    {
        $safe = static fn (string $value) => preg_replace('/[^a-zA-Z0-9_]/', '_', $value);
        $lines = ['erDiagram'];
        $ids = [];
        $optional = [];
        foreach ($schema['tables'] as $n => $table) {
            $id = 'T'.($n + 1);
            $ids[$table['name']] = $id;
            $label = $safe($table['name']);
            if (! $table['columns']) {
                $lines[] = '    '.$id.'["'.$label.'"]';

                continue;
            }
            $lines[] = '    '.$id.'["'.$label.'"] {';
            $used = [];
            foreach ($table['columns'] as $col) {
                $optional[$table['name']][$col['name']] = $col['nullable'];
                $keys = array_filter(['PK' => $col['primary'], 'FK' => $col['foreign'], 'UK' => $col['unique']]);
                $type = preg_replace('/[^a-zA-Z0-9_()\[\]-]/', '_', str_replace(', ', '_', $col['type']));
                $attribute = $safe($col['name']);
                if (! preg_match('/^[a-zA-Z_]/', $attribute) || in_array(strtoupper($attribute), ['PK', 'FK', 'UK'], true)) {
                    $attribute = 'c_'.$attribute;
                }
                $base = $attribute;
                for ($i = 2; isset($used[$attribute]); $i++) {
                    $attribute = $base.'_'.$i;
                }
                $used[$attribute] = true;
                $line = '        '.$type.' '.$attribute;
                $line .= $keys ? ' '.implode(', ', array_keys($keys)) : '';
                if ($col['nullable'] || $attribute !== $col['name']) {
                    $line .= ' "'.$safe($col['name']).($col['nullable'] ? ' nullable' : '').'"';
                }
                $lines[] = $line;
            }
            $lines[] = '    }';
        }
        foreach ($schema['edges'] as $edge) {
            $link = $edge['kind'] === 'foreign' ? '--' : '..';
            $left = str_starts_with($edge['cardinality'], 'N') ? '}o' : '|o';
            $nullable = false;
            foreach ($edge['columns'] as $name) {
                $nullable = $nullable || ($optional[$edge['from']][$name] ?? false);
            }
            $right = str_ends_with($edge['cardinality'], 'N') ? 'o{' : ($nullable ? 'o|' : '||');
            $label = $edge['kind'] === 'foreign' ? implode('_', $edge['columns']) : $edge['relations'][0]['type'];
            $lines[] = '    '.$ids[$edge['from']].' '.$left.$link.$right.' '.$ids[$edge['to']].' : "'.$safe($label).'"';
        }

        return implode("\n", $lines)."\n";
    }
}

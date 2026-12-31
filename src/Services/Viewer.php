<?php

declare(strict_types=1);

namespace LaraCare\SchemaVisualizr\Services;

use Illuminate\Http\Response;

final class Viewer
{
    public function __invoke(Diagram $diagram): Response
    {
        abort_unless(app()->environment('local') && config('schema-visualizr.enabled'), 404);

        return response($diagram->generate('html'), 200, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Content-Security-Policy' => "default-src 'none'; script-src 'unsafe-inline'; style-src 'unsafe-inline'; img-src data: blob:; base-uri 'none'; frame-ancestors 'none'; form-action 'none'",
        ]);
    }
}

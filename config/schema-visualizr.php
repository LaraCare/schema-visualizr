<?php

return [
    // Only the local environment may serve diagrams. The CLI works independently.
    'enabled' => env('SCHEMA_VISUALIZR_ENABLED', true),
    'prefix' => 'svr',
    'middleware' => ['web'],
    'migrations' => [database_path('migrations')],
    'models' => [app_path('Models')],
    'exclude' => [],
];

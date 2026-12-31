<?php

declare(strict_types=1);

namespace LaraCare\SchemaVisualizr\Providers;

use Illuminate\Support\ServiceProvider;
use LaraCare\SchemaVisualizr\Commands\VisualizrCommand;
use LaraCare\SchemaVisualizr\Services\Viewer;

final class SchemaVisualizrProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/schema-visualizr.php', 'schema-visualizr');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([VisualizrCommand::class]);
            $this->publishes([
                __DIR__.'/../../config/schema-visualizr.php' => config_path('schema-visualizr.php'),
            ], 'schema-visualizr-config');
        }
        if (! $this->app->environment('local') || ! config('schema-visualizr.enabled')) {
            return;
        }
        $router = $this->app->make('router');
        $prefix = trim(config('schema-visualizr.prefix'), '/');
        $middleware = config('schema-visualizr.middleware');
        foreach (['' => 'index', '/diagrams' => 'diagrams', '/diagrams/class' => 'class'] as $suffix => $name) {
            $router->get($prefix.$suffix, Viewer::class)->middleware($middleware)->name('schema-visualizr.'.$name);
        }
        $router->get('class-diagram', Viewer::class)->middleware($middleware)->name('schema-visualizr.legacy');
    }
}

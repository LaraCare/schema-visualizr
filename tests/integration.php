<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use LaraCare\SchemaVisualizr\Providers\SchemaVisualizrProvider;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

require __DIR__.'/../vendor/autoload.php';

function check(bool $condition, string $description): void
{
    if (! $condition) {
        throw new RuntimeException($description);
    }
}

$dir = sys_get_temp_dir().'/visualizr-'.bin2hex(random_bytes(8));
mkdir($dir.'/bootstrap/cache', 0700, true);
mkdir($dir.'/config');
mkdir($dir.'/vendor/composer', 0700, true);
try {
    $package = json_decode(file_get_contents(__DIR__.'/../composer.json'), true, flags: JSON_THROW_ON_ERROR);
    file_put_contents($dir.'/vendor/composer/installed.json', json_encode(['packages' => [$package]]));
    file_put_contents($dir.'/composer.json', json_encode(['autoload' => ['psr-4' => ['App\\' => 'app/']]]));
    file_put_contents($dir.'/config/app.php', '<?php return ["name"=>"Integration","env"=>"local","key"=>"'.str_repeat('x', 32).'"];');
    $app = Application::configure(basePath: $dir)->withMiddleware()->create();
    $app->make(Illuminate\Contracts\Http\Kernel::class);
    $kernel = $app->make(Kernel::class);
    $kernel->bootstrap();
    check($app->getProvider(SchemaVisualizrProvider::class) !== null, 'Package discovery');
    config([
        'schema-visualizr.migrations' => [__DIR__.'/fixtures/migrations'],
        'schema-visualizr.models' => [__DIR__.'/fixtures/Models'],
        'session.driver' => 'array',
    ]);
    $app['router']->getRoutes()->refreshNameLookups();
    foreach (['/svr', '/svr/diagrams', '/svr/diagrams/class', '/class-diagram'] as $path) {
        $response = $app['router']->dispatch(Request::create($path));
        check($response->getStatusCode() === 200, $path);
        check(str_contains($response->getContent(), 'order_items'), 'Rendered payload');
        check(str_contains($response->headers->get('Cache-Control'), 'no-store'), 'Cache guard');
    }
    foreach (['html', 'json', 'mermaid'] as $format) {
        $ext = $format === 'mermaid' ? 'mmd' : $format;
        $args = ['--format' => $format, '--strict' => true];
        check($kernel->call('visualizr:generate', $args) === 0, $kernel->output());
        $file = $dir.'/storage/app/schema-visualizr/schema.'.$ext;
        check(is_file($file) && str_contains(file_get_contents($file), 'order_items'), 'Export '.$format);
        check($kernel->call('visualizr:generate', $args) === 1, 'Protect existing output');
        check($kernel->call('visualizr:generate', $args + ['--force' => true]) === 0, 'Force overwrite');
    }
    check($kernel->call('visualizr:generate', ['--format' => 'xml']) === 2, 'Reject unsupported format');
    config(['schema-visualizr.models' => [$dir.'/missing']]);
    check($kernel->call('visualizr:generate', ['--strict' => true, '--output' => 'bad.html']) === 1 && ! is_file($dir.'/bad.html'), 'Strict mode');
    config(['schema-visualizr.enabled' => false]);
    foreach (['local', 'production'] as $env) {
        $app['env'] = $env;
        config(['schema-visualizr.enabled' => $env === 'production']);
        try {
            $app['router']->dispatch(Request::create('/svr'));
            throw new RuntimeException('Viewer exposed in '.$env);
        } catch (NotFoundHttpException) {
            // Cached routes must also be denied.
        }
    }
    echo 'Laravel '.Application::VERSION.": discovery, route guards, aliases, CLI and overwrite tests passed.\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e."\n");
    $failed = true;
} finally {
    (new Filesystem)->deleteDirectory($dir);
}
exit(isset($failed) ? 1 : 0);

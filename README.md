# Schema Visualizr

A development-only Laravel package for exploring database tables and Eloquent relationships. It reads PHP source, not database records. The browser viewer and standalone HTML report work without a CDN, Node, a frontend build, or published assets.

**Package:** `lara-care/schema-visualizr` · **Namespace:** `LaraCare\SchemaVisualizr` · **License:** MIT

## Requirements

- Laravel 12 with PHP 8.2+ or Laravel 13 with PHP 8.3+.
- Composer 2. The package uses `nikic/php-parser` and Laravel's Illuminate components.
- A modern browser for the interactive view. No running database is needed by the analyzer. Your application's own middleware or boot code may still require its usual services.

## Install from the ZIP

1. Extract the archive into your Laravel application so the package manifest is at `packages/schema-visualizr/composer.json`. If upgrading, use a clean directory rather than overlaying the previous package.
2. Run these commands from the **application root**. If you already have a path repository for this package, skip the first command.

```sh
composer config repositories.visualizr path packages/schema-visualizr
composer require --dev "lara-care/schema-visualizr:@dev"
php artisan optimize:clear
php artisan visualizr:generate
```

The `@dev` constraint applies only to this local, untagged package. No registry publication is required. If you use Composer's `dont-discover`, add `LaraCare\SchemaVisualizr\Providers\SchemaVisualizrProvider::class` to `bootstrap/providers.php` manually.

3. Open `storage/app/schema-visualizr/schema.html` in a browser, or with `APP_ENV=local` start your app and visit `/svr`. For example, `php artisan serve` normally serves the page at `http://127.0.0.1:8000/svr`. Refresh to rescan the files. The viewer does not run migrations.

**Keep the viewer private.** Install as a development dependency and do not expose the local development server publicly. The route requires the local environment, even when routes are cached. Generated reports contain schema and source metadata; do not place them in `public/` unless you intend to share that information.

## Generate reports

```sh
php artisan visualizr:generate                            # Interactive HTML
php artisan visualizr:generate --format=json             # Complete graph
php artisan visualizr:generate --format=mermaid          # Mermaid ER diagram
php artisan visualizr:generate --strict --force          # Replace only on a clean scan
php artisan visualizr:generate --output=docs/schema.html
```

The default location is `storage/app/schema-visualizr/`, with filenames `schema.html`, `schema.json`, and `schema.mmd`. A relative `--output` path resolves from the application root. An existing file is protected unless you pass `--force`. The command returns a nonzero exit code on invalid options, an empty scan, write errors, or warnings in strict mode. Without `--strict`, the export includes any scan warnings.

## Explore the diagram

- Click a table to inspect its model, column definitions, indexes, relationships and source locations. Expand a column for its nullability, type and migration line.
- Search for a table or column. Choose a result to center that table. **Focus on related tables** isolates it and its immediate neighbors.
- Drag a table to reposition it. Drag the background to pan, scroll or pinch to zoom, and use **Fit diagram** to recenter. **Auto layout** restores the initial positions. The viewer never writes to the Laravel project.
- `+` / `−` zoom, `0` fits the diagram, `/` focuses search, and Escape clears the selection or closes the mobile inspector.
- **Export → PNG image** captures the visible graph with its current layout and filters. **Schema JSON** exports the complete analysis, not just the focused tables. Layout changes last only for the current page.

| Mark | Meaning |
| --- | --- |
| PK / FK / UK | Primary key / declared foreign key / single-column unique key |
| `?` | Nullable column |
| Solid blue | Migration-declared constraint |
| Dashed purple | Eloquent association without a matching constraint |
| 1 / N | One / many at that end of the link. A unique foreign key can make an association one-to-one. |

A composite unique index appears in Details, not as a separate UK on each constituent column. A matching Eloquent method enriches a foreign key rather than adding a second line. An unconstrained `foreignId()` is a column, not a database constraint.

## Configure scan paths

```sh
php artisan vendor:publish --tag=schema-visualizr-config
```

Edit `config/schema-visualizr.php`. Example:

```php
return [
    'enabled' => env('SCHEMA_VISUALIZR_ENABLED', true),
    'prefix' => 'svr',
    'middleware' => ['web', 'auth'],
    'migrations' => [database_path('migrations'), base_path('modules/Billing/migrations')],
    'models' => [app_path('Models'), app_path('Domains/Billing/Models')],
    'exclude' => ['cache', 'cache_locks', 'failed_jobs'],
];
```

Paths are scanned recursively. Use one logical schema per scan and keep paths narrow. Set `SCHEMA_VISUALIZR_ENABLED=false` to disable the web viewer without disabling the command. Rebuild or clear cached configuration and routes after changes. The legacy `/class-diagram` URL remains available independently of the configurable prefix.

## What the scanner understands

1. **Models:** resolves namespaces, imported aliases, commonly used Eloquent base classes, local inheritance, explicit table names and primary keys, and UUID/ULID conventions. It does not instantiate models, invoke methods, or treat `$fillable` as proof that a column exists.
2. **Migrations:** reads `up()` in filename order. It handles literal `Schema::create`, `table`, `rename`, `drop` and `dropIfExists` operations, common Blueprint types, timestamps, soft deletes, morph columns, index declarations, changes and column renames. It recognizes `foreignId`, `foreignIdFor`, UUID/ULID equivalents, `constrained()`, explicit `foreign()->references()->on()` chains, composite keys and referential actions.
3. **Relationships:** reads direct returned Eloquent calls including `belongsTo`, `hasOne`, `hasMany`, `belongsToMany`, common morph methods and through associations. Pivot tables are connected when present. A `morphTo()` without a concrete target appears in Details, not as an invented foreign key.
4. **Merge:** the graph uses migration columns as the source of truth. Models without a matching migration appear with a warning and no fabricated columns. The JSON contains `version`, `tables`, `edges`, and `warnings`; edges retain their source, column lists, cardinality and matching methods.

### Limits

This is a **static view of source code**, not a live database audit. It cannot verify which migrations ran, driver-specific SQL types, or drift in a deployed database. It does not interpret arbitrary raw SQL, database dumps, blueprint macros, application helpers, dynamic target expressions, conditionals, loops, or runtime table and key overrides. Some unsupported patterns yield warnings; others may be missed. Review the generated graph against your code before relying on it. Complex graphs may need manual repositioning. Mermaid normalizes identifiers and type punctuation; use HTML or JSON for exact source labels.

## PHP API

```php
use LaraCare\SchemaVisualizr\Services\Diagram;

$diagram = app(Diagram::class);
$graph = $diagram->schema();
$html = $diagram->generate('html');
$mermaid = $diagram->generate();  // Mermaid ER text
```

## Upgrading from the original package

The Composer name, provider namespace, `visualizr:generate` and common diagram URLs are retained. The command now defaults to HTML instead of writing Mermaid text to a `.puml` file. The PHP service's default export is an ER diagram, not a UML class diagram. The old reflection parser, contact page, bundled site assets and asset publishing tag are removed. Remove any previously published `public/vendor/lara-care/schema-visualizr` files after confirming they are no longer referenced.

## Development and verification

From the **package root**, run `composer install` then `composer test`. Tests use a six-table example and temporary fixtures, including composite and self-referential keys, model-only links, migration changes, malformed files, non-execution checks, package discovery, CLI exports and viewer access controls. The example contains no application data.

Original package by Jery Foto.

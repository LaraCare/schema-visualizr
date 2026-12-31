# Schema Visualizr

[![Latest stable release](https://img.shields.io/packagist/v/lara-care/schema-visualizr)](https://packagist.org/packages/lara-care/schema-visualizr)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

**Turn Laravel migrations and Eloquent models into an interactive entity–relationship (ER) diagram.** Search for a column, trace a foreign key, or see which relationships exist only in your models.

Schema Visualizr reads PHP source files. It does not run migrations, invoke model methods, or query application records. Use the local viewer for a fresh scan on each page load, or export a standalone HTML report to open offline.

[Quick start](#quick-start) · [Explore the diagram](#explore-the-diagram) · [Export](#export) · [Configuration](#configuration) · [Troubleshooting](#troubleshooting) · [Upgrade from 1.x](#upgrade-from-1x)

## Quick start

Use **Composer 2** with Laravel 12 (PHP 8.2+) or Laravel 13 (PHP 8.3+). The viewer needs a modern browser. No Node.js, frontend build, CDN, or asset publishing is required.

From your Laravel application's root, install the [Packagist package](https://packagist.org/packages/lara-care/schema-visualizr) as a development dependency:

```bash
composer require --dev "lara-care/schema-visualizr:^2.0"
php artisan visualizr:generate
```

Laravel discovers the service provider automatically. Open `storage/app/schema-visualizr/schema.html` in a browser. This file is a snapshot: regenerate it with `php artisan visualizr:generate --force` after changing the schema.

**Prefer a fresh diagram on every reload?** Set `APP_ENV=local` in your application's `.env`, then run:

```bash
php artisan serve
```

Visit [http://127.0.0.1:8000/svr](http://127.0.0.1:8000/svr), or use the address printed by Artisan and append `/svr`. Reload the page to scan the latest source. You do not need to generate a file first.

> **Keep diagrams private.** Reports can reveal table names, relationships, and source locations. Keep them outside `public/` and review them before sharing. The viewer is restricted to the local environment. The CLI can still generate reports when the viewer is disabled.

## Explore the diagram

Suppose the `orders` migration contains `$table->foreignId('user_id')->constrained();` and the `Order` model's `user()` method returns `$this->belongsTo(User::class)`. The diagram shows one link from `orders.user_id` to `users.id`, with the Eloquent method attached to that link.

If you remove `constrained()` but retain the model relationship, the link becomes **Eloquent only**. A column named `user_id` is not, by itself, evidence of a foreign key.

| Diagram mark | Meaning |
| --- | --- |
| Solid blue line | Foreign key declared in a migration |
| Dashed purple line | Eloquent association without a matching constraint |
| `PK` / `FK` / `UK` | Primary key / foreign key / single-column unique key |
| `?` | Nullable column |
| `1` / `N` | One / many at that end of the link |

- Press `/` to search for a table or column. Select a result to center its table.
- Select a table to inspect its model, columns, indexes, and relationships. Expand a column to see its type, nullability, and source location. Composite unique indexes appear in **Details**.
- Choose **Focus on related tables** to isolate the selected table and its immediate neighbors. Use **Show all tables** to return.
- Drag tables to rearrange them or drag the background to pan. Use `+` and `-` to zoom, `0` to fit the diagram, and **Auto layout** to reset positions. Layout changes are temporary.

## Export

Run these commands from the application root. Each format writes to `storage/app/schema-visualizr/` by default.

| Command | Output | Use |
| --- | --- | --- |
| `php artisan visualizr:generate` | `schema.html` | Offline interactive viewer |
| `php artisan visualizr:generate --format=json` | `schema.json` | Full graph, including tables, edges, and warnings |
| `php artisan visualizr:generate --format=mermaid` | `schema.mmd` | Mermaid ER diagram source |

To choose a different destination, pass `--output`. Relative paths start at the Laravel project root.

```bash
php artisan visualizr:generate --output=storage/app/diagrams/catalog.html
```

The command protects existing files. To replace a report **only when the scan has no warnings**, use:

```bash
php artisan visualizr:generate --strict --force
```

Without `--strict`, a scan can produce a report with warnings. An empty scan, invalid options, or a write failure returns a nonzero exit code.

In the viewer, **Export → PNG image** captures the current layout and filters. **Export → Schema JSON** includes the complete graph, even when you have focused on a single table.

## Configuration

The defaults scan `database/migrations` and `app/Models` recursively. To change the scan paths, skip tables, or customize the route, publish the configuration:

```bash
php artisan vendor:publish --tag=schema-visualizr-config
```

Edit `config/schema-visualizr.php`. For example, a project with a separate billing module could use:

```php
<?php

return [
    'enabled' => env('SCHEMA_VISUALIZR_ENABLED', true),
    'prefix' => 'svr',
    'middleware' => ['web', 'auth'],
    'migrations' => [
        database_path('migrations'),
        base_path('modules/Billing/migrations'),
    ],
    'models' => [
        app_path('Models'),
        app_path('Domains/Billing/Models'),
    ],
    'exclude' => ['cache', 'cache_locks', 'failed_jobs'],
];
```

Use directories that exist in your project. The `exclude` list takes exact table names and removes their links from the diagram. Keep each scan to one logical schema.

- **Disable the web viewer:** set `SCHEMA_VISUALIZR_ENABLED=false` in `.env`. This leaves the command available.
- **Change the URL:** set `prefix` to a path such as `tools/schema`. The legacy `/class-diagram` alias remains available independently of the prefix while the local viewer is enabled.
- **Refresh cached settings:** after changing the environment or routes, run `php artisan config:clear` and `php artisan route:clear`.

## What the scan can tell you

The analyzer reads migration `up()` methods in filename order. It tracks common Blueprint column types, nullability, indexes, foreign keys, and operations such as renames, changes, and drops. It also recognizes directly returned Eloquent relationships, including `belongsTo`, `hasOne`, `hasMany`, `belongsToMany`, and common polymorphic and through relationships.

Migrations supply the column definitions. A model without a matching migration appears with a warning rather than columns inferred from `$fillable`. A `morphTo()` relationship without a concrete target appears in **Details**, not as an invented foreign key.

**This is a source diagram, not an audit of a running database.** It cannot tell you which migrations ran or whether the deployed database has drifted. Raw SQL, schema dumps, macros, helpers, conditionals, loops, and runtime overrides can produce incomplete results, sometimes without warnings. Use HTML or JSON for exact source labels; Mermaid normalizes some identifiers and type names.

## PHP API

In a development environment, resolve the diagram service from Laravel's container:

```php
use LaraCare\SchemaVisualizr\Services\Diagram;

$diagram = app(Diagram::class);

$graph = $diagram->schema();           // Array: version, tables, edges, warnings
$html = $diagram->generate('html');    // Standalone HTML string
$json = $diagram->generate('json');    // JSON string
$mermaid = $diagram->generate();       // Mermaid ER source
```

The PHP API returns content without writing a file. Unlike the Artisan command, `generate()` defaults to Mermaid.

## Troubleshooting

### Artisan reports no commands in the "visualizr" namespace

Check the installed version and refresh Laravel's package discovery:

```bash
composer show lara-care/schema-visualizr
php artisan package:discover
php artisan list visualizr
```

- **Installed version is 1.0.0:** follow [Upgrade from 1.x](#upgrade-from-1x). That release does not register the command. Clearing caches or manually registering its provider will not fix it.
- **The package is missing:** install it using the [quick start](#quick-start). A deployment using `composer install --no-dev` intentionally omits it.
- **Version 2.x is installed:** check `extra.laravel.dont-discover` in the application's `composer.json` for `*` or `lara-care/schema-visualizr`. If discovery is deliberately disabled, add this entry to the existing array in `bootstrap/providers.php` in an application that always installs development dependencies:

```php
LaraCare\SchemaVisualizr\Providers\SchemaVisualizrProvider::class,
```

If your deployment omits development dependencies, prefer automatic discovery so Laravel does not try to load an absent provider.

### The viewer returns 404

Check that `APP_ENV=local` and `SCHEMA_VISUALIZR_ENABLED=true`, then confirm the configured prefix. Clear the configuration and route caches, then run `php artisan route:list --path=svr` with your prefix. If you added `auth` middleware, sign in first.

### The report is empty, incomplete, or already exists

Check the configured scan directories, excluded tables, and reported warnings. For an existing file, choose a new `--output` path or use `--force` to replace it. If the table exists only in a database dump or raw SQL, it may not appear in the diagram.

## Upgrade from 1.x

A `^1.0` constraint will not select version 2. If the package is already in `require-dev`, run the install command from [Quick start](#quick-start). If it is in `require`, move it to `require-dev` and upgrade:

```bash
composer remove lara-care/schema-visualizr --no-update && \
  composer require --dev "lara-care/schema-visualizr:^2.0"
php artisan list visualizr
```

If you previously installed a ZIP through a Composer path repository, remove the local repository entry for this package before switching to Packagist. Keep any unrelated repositories.

- The command now defaults to `schema.html`. For Mermaid, use `--format=mermaid` and update scripts that expected a `.puml` file.
- The PHP service now generates ER diagrams rather than UML class diagrams.
- The old asset publishing tag is no longer needed. Remove previously published assets only after confirming your application no longer uses them.

## Development and license

From a clone of the [package repository](https://github.com/LaraCare/schema-visualizr), run:

```bash
composer install
composer test
```

The suite covers schema analysis, discovery, viewer access, exports, and overwrite protection. For a [bug report](https://github.com/LaraCare/schema-visualizr/issues), include your PHP, Laravel, and package versions, the command or URL, and a minimal migration or model that reproduces the issue. Remove private data before posting.

Created by **Jery Foto**. Distributed under the [MIT license](LICENSE).

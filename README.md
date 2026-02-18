# Cache Pre-Warming

> **Currently in a testing phase and no where near a release**

[![Tests](https://github.com/CodeWithDennis/laravel-model-cache/actions/workflows/tests.yml/badge.svg?branch=master)](https://github.com/CodeWithDennis/laravel-model-cache/actions/workflows/tests.yml)
[![License](https://img.shields.io/github/license/CodeWithDennis/laravel-model-cache)](https://github.com/CodeWithDennis/laravel-model-cache/blob/master/LICENSE.md)
[![PHP Version](https://img.shields.io/packagist/php-v/codewithdennis/laravel-model-cache)](https://packagist.org/packages/codewithdennis/laravel-model-cache)
[![Laravel](https://img.shields.io/badge/Laravel-12.x-red)](https://laravel.com)

Add the trait to a model and get TTL-based query caching. Optionally use pre-warming to cache heavy queries indefinitely.

---

## Installation

```bash
composer require codewithdennis/laravel-model-cache
```

The package registers itself via Laravel’s package discovery (service provider in `composer.json`). The `model-cache:prewarm` command is registered by that provider.

**If the command is not available** (e.g. you use a path repository or discovery is disabled), register the provider manually. In Laravel 11, add this to `bootstrap/providers.php`:

```php
return [
    // ... your app providers
    \CodeWithDennis\LaravelModelCache\LaravelModelCacheServiceProvider::class,
];
```

Then run `php artisan list` and you should see `model-cache:prewarm`.

**Cache driver:** Use a driver that supports tags (`array`, `redis`, or `memcached`). The `file` and `database` drivers do not support tagging; cache invalidation on model events will not work with them.

Add the trait to any model:

```php
use CodeWithDennis\LaravelModelCache\Traits\HasCache;

class User extends Model
{
    use HasCache;
}
```

---

## Part 1: Normal Caching

With the trait added, every query is cached after it runs. The first run hits the database and stores the result; later runs with the same query read from cache until it expires (default 10 minutes).

**Use it for:** data that changes now and then.

**Example**

```php
$users = User::query()
    ->where('active', true)
    ->orderBy('name')
    ->get();
```

The first call hits the database. The next calls with the same query use the cache until the TTL expires, then the next request refreshes it from the database.

**Configuration** — Change how long the cache lasts:

```php
public function cacheTtl(): int
{
    return 3600; // 1 hour
}
```

or

```php
protected int $cacheTtl = 300; // 5 minutes
```

---

## Part 2: Pre-Warming (additional feature)

Pre-warming caches a query indefinitely by running it ahead of time (e.g. in a scheduled command). The first visitor and everyone after get the result from cache—no slow first request.

**Why use it?** — Without pre-warming, the first user who hits a heavy query pays the full cost: the database runs it, and they wait. Everyone else benefits from the cache. Pre-warming runs that query once (e.g. in a scheduled job or right after deploy) and fills the cache. When the first user arrives, the result is already there—no cold start.

**Use it for:** data that rarely changes—dashboard stats, totals, reference data.

**Example**

Call `warmup()` before the query:

```php
$stats = User::query()
    ->where('active', true)
    ->where('created_at', '>=', now()->startOfMonth())
    ->orderBy('created_at')
    ->warmup()
    ->get();
```

**Run it with the package command** — Use `->warmup()` in your code wherever you need a query cached indefinitely. Then run:

```bash
php artisan model-cache:prewarm
```

The command **scans your codebase** (by default the `app/` directory) for any query that chains `->warmup()`, e.g.:

```php
User::query()->where('active', true)->warmup()->get();
```

It runs each of those expressions so the cache is filled. You don’t copy queries into a command or register them manually.

- **Paths:** Configurable via `config('model-cache.prewarm_paths', ['app', 'routes'])`. Add `--path=other/dir` to scan extra paths (can be passed multiple times).
- **Variables:** Expressions run in isolation (see prewarm logic below). Use constant arguments in prewarm queries (e.g. `->where('active', true)`); variables like `$id` would be undefined when the command runs.
- **Dry run:** Use `--dry-run` to only list found expressions without running them.

**What does warmup() do?** — It stores the result with no expiry instead of using the model’s TTL. Same caching behaviour, no expiry.

### Prewarm logic (discovery and execution)

The command discovers and runs `->warmup()` chains automatically:

1. **Scan** — All PHP files under the configured paths (and any `--path` options) are scanned. Default paths are `app` and `routes` (relative to the project base).

2. **Discover** — The scanner uses the PHP AST to find method chains that contain `->warmup()`. Only chains that **start with a static call** are used (e.g. `User::query()->where(...)->warmup()->get()`). Chains on variables (e.g. `$qb->warmup()->get()`) are ignored, because they can’t be run without that variable.

3. **Extract** — For each match, the full chain from the root (e.g. `User::query()`) to the terminal call (e.g. `->get()`, `->first()`, `->count()`, etc.) is extracted as a single expression.

4. **Execute** — Each expression is run in a temporary PHP file that reuses the **namespace and `use` statements** from the original source file, so class names (e.g. `User`) resolve correctly. Closure parameter types inside `->with(...)` are stripped so the code runs whether Laravel passes a `Relation` or `Builder`. The snippet is executed with `require`, so the app is already bootstrapped and the cache is populated.

5. **Output** — The command prints how many expressions were found, then for each run: **Prewarmed** (success), **Failed** (exception message), and a short **summary** (counts). With `--dry-run`, it only lists file paths and the shortened expressions.

Use constant arguments in prewarm queries; the expression runs in isolation, so any variable would be undefined.

---

## How it works (diagram)

```mermaid
flowchart LR
  A1[Command runs] --> B1["Run query (with warmup)"]
  B1 --> C1[Cache with No TTL]
  C1 --> D[Request]
  A2[First request] --> B2[Run query]
  B2 --> C2[Cache with TTL]
  C2 --> D
  D --> E[Cache hit]
  E -->|TTL only| F["After TTL → DB again"]
```

Left path: pre-warming (cache forever). Right path: normal caching (cache for a set time; when it expires, the next request hits the database again).

---

## Supported methods

Both normal caching and pre-warming support:  
`get`, `first`, `find`, `findMany`, `pluck`, `value`, `sole`, `count`, `exists`, `doesntExist`, `sum`, `avg`, `average`, `min`, `max`, `paginate`, `simplePaginate`.

---

## Cache invalidation

Cache is invalidated automatically on model **created**, **updated**, **deleted**, and **restored** (soft deletes) events.

---

## Requirements

- PHP 8.4+
- Laravel 12.x

Uses your Laravel cache (see `config/cache.php`). Models without the trait are not cached.

---

## License

MIT. See [LICENSE.md](LICENSE.md) for details.

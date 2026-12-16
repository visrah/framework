<p align="center">
  <img alt="FastLara" src="resources/branding/logo-banner.png" width="500">
</p>

<p align="center"><strong>Same Laravel. More performance.</strong></p>

<p align="center">
  A performance-focused distribution of Laravel. Run your existing applications faster with less overhead.
</p>

<p align="center"><strong>Fully sponsored by</strong></p>

<p align="center">
  <a href="https://layeron.dev">
    <picture>
      <source media="(prefers-color-scheme: dark)" srcset="resources/branding/layeron-dark.png">
      <img alt="Layeron" src="resources/branding/layeron-light.png" width="160">
    </picture>
  </a>
</p>

<p align="center">
  <a href="#installation">Installation</a> ·
  <a href="#features">Features</a> ·
  <a href="#benchmarks">Benchmarks</a> ·
  <a href="#configuration">Configuration</a> ·
  <a href="#compatibility">Compatibility</a>
</p>

<p align="center">
  <img alt="PHP 8.3+" src="https://img.shields.io/badge/PHP-8.3%2B-777BB4?logo=php&logoColor=white">
  <img alt="Laravel 13" src="https://img.shields.io/badge/Laravel-13-FF2D20?logo=laravel&logoColor=white">
  <img alt="MIT license" src="https://img.shields.io/badge/license-MIT-green">
</p>

## What is FastLara?

FastLara is an independent performance-focused distribution of Laravel, built to accelerate existing applications while retaining the Laravel API, ecosystem dependency compatibility and `Illuminate` namespaces.

FastLara releases will follow the corresponding Laravel version numbers one-to-one.

This repository contains `fastlara/framework`, which replaces the corresponding `laravel/framework` package. See the [FastLara starter application](https://github.com/FastLara/laravel) for new projects.

Keep your controllers, models, middleware and business logic. FastLara reduces repeated work, database round trips, allocations and worker overhead.

## Features

- **Eloquent:** accelerated model hydration, attribute access, serialization, dirty tracking and eager loading.
- **Automatic relationship hydration:** eligible `belongsTo` relationships and pagination counts can be loaded in a single SQL query.
- **Database:** faster SQL compilation, binding preparation, bulk operations and optional native prepared statement reuse.
- **HTTP:** indexed route matching, faster middleware ordering and request initialization.
- **Container and events:** reduced reflection and dependency resolution overhead.
- **Validation and API resources:** faster wildcard validation and conditional resource processing.
- **Queues:** faster payload processing and job dispatch.
- **Octane:** reduced worker lifecycle overhead and an optional direct FrankenPHP runtime.
- **Serializable Closure:** bounded closure templates to reduce repeated deserialization work and memory retention.

## Benchmarks

**8.3× higher peak HTTP throughput** in the Chirper development benchmark.

| HTTP throughput | Peak successful RPS |
| --- | ---: |
| Original Laravel (historical baseline) | 137 |
| FastLara | **1,141.6** |

| Framework operation | Speedup |
| --- | ---: |
| Route matching (10,000 routes) | 61.3× |
| Eloquent scalar hydration | 7.6× |
| Model serialization | 3.7× |
| Dirty tracking | 3.1× |

The unchanged Chirper workload uses Eloquent, MySQL and compressed JSON. FastLara was tested with one logical CPU, four FrankenPHP workers, PHP 8.5.13, a 64 MiB tracing JIT buffer and 500 requests per worker. The peak is a ten-second overload window with dropped iterations, not sustainable throughput. Internal measurements are isolated benchmarks; historical runtime settings may differ.

## Installation

Create a FastLara application with Composer:

```bash
composer create-project fastlara/laravel my-app
```

### Existing Laravel 13 applications

Existing Laravel 13 applications can install the compatible framework distribution:

```bash
composer remove laravel/framework --no-update
composer require fastlara/framework --with-all-dependencies
```

If your frontend build explicitly scans Laravel's vendor directory, update that source path from `vendor/laravel/framework` to `vendor/fastlara/framework`.

Other packages:

- [Framework](https://github.com/FastLara/framework)
- [Octane](https://github.com/FastLara/octane)
- [Serializable Closure](https://github.com/FastLara/serializable-closure)

## Configuration

General framework optimizations are available by default. Enable the experimental fast paths through environment variables:

```dotenv
FASTLARA_HYDRATION=scalar
FASTLARA_PREPARED_READS=1
FASTLARA_OCTANE_DIRECT=1
```

| Setting | Description |
| --- | --- |
| `FASTLARA_HYDRATION=scalar` | Also loads eligible `belongsTo` relationships and pagination counts with one rewritten SQL query. Results remain full Eloquent models. |
| `FASTLARA_PREPARED_READS=1` | Reuses up to 16 native prepared statements per eligible MySQL or SQLite connection, with fresh execution and bindings on every read. |
| `FASTLARA_OCTANE_DIRECT=1` | Runs FrankenPHP directly without the resident Artisan supervisor when supported. |

`FASTLARA_HYDRATION` has three values:

| Value | Model hydration | Rewritten SQL |
| --- | --- | --- |
| `object` (default) | Rows are cloned from one initialized model per result | No |
| `scalar` | Same as `object` | Joined `belongsTo` eager loads and pagination counts |
| `off` | Laravel's `newFromBuilder()` for every row | No |

Template hydration is on by default because it produces the same models as Laravel does. Instead of running the constructor for every row, the query builds one model the normal way and clones it for each row, including single rows from `find()` and `first()`. Casts, a `casts()` method, accessors, mutators, scopes, `booted()` hooks, soft deletes, UUID keys, base model classes and `retrieved` listeners all keep working. A model is hydrated the Laravel way when it overrides `__construct`, `newInstance`, `newFromBuilder`, `fill`, `setRawAttributes`, `setConnection`, `setTable` or `mergeCasts`, defines `__clone`, or uses a trait with its own `initialize` method.

Scalar mode changes the SQL that is sent, so it stays opt-in. It learns supported relationships automatically, without per-model or per-relation configuration. Unsupported operations use Laravel's ordinary execution path. If the database rejects the joined statement, or returns keys that are not native integers, the relationship goes back to the ordinary queries for the rest of the process. Deadlocks and lost connections are reported as usual and are never retried through the ordinary queries.

The hydration mode is read from `database.eloquent_hydration` once per application instance, which under Octane means once per request. If you change it at runtime, call `Illuminate\Database\Eloquent\Builder::flushHydrationMode()` afterwards.

Prepared reads and direct mode are disabled by default. The narrower `FASTLARA_JOIN_STATEMENTS=1` option enables prepared statement reuse only for eligible scalar JOIN reads.

Database fast paths can also be set per connection in `config/database.php`. A connection key always takes precedence over the environment variable, and it keeps working with `php artisan config:cache`, where `.env` is no longer read at runtime:

| Connection key | Drivers | Description |
| --- | --- | --- |
| `prepared_reads` | MySQL, SQLite | Same as `FASTLARA_PREPARED_READS`. MySQL also needs `PDO::ATTR_EMULATE_PREPARES => false` in `options`. |
| `join_statements` | MySQL, SQLite | Same as `FASTLARA_JOIN_STATEMENTS`. |
| `prepared_reads_limit` | MySQL, SQLite | Cached statements per connection, default `16`. Each one holds a server-side statement, counted against MySQL's `max_prepared_stmt_count`. If that limit is hit, the cache is cleared and the statement is prepared again once. |
| `prepared_reads_ttl` | MySQL, SQLite | Maximum age of the cache in seconds, default `300`. When it is reached, the next read clears the cache and prepares its statement again. `0` turns the limit off. |
| `single_round_trip_reads` | PostgreSQL | Sends eligible `select` queries outside transactions in one round trip instead of prepare, execute and close. Also reads `FASTLARA_PG_SINGLE_READS`. |

The cache of prepared reads is kept across inserts, updates, deletes and transactions run by the framework. It is cleared by every other statement on the connection, whichever method sends it: DDL, `USE`, `SET`, `CALL`, `PRAGMA`, `SHOW`, several statements in one string, and anything passed to `unprepared()`. It is also cleared on every call to `getPdo()`, `getReadPdo()` or `getRawPdo()` from application code, by `setPdo()`, `setReadPdo()` and reconnects, after each migration that runs in the same process (for every connection opened in that process), and when attributes of a PDO handed out by `getPdo()` are changed.

A cached statement keeps the column names it had when it was prepared. A schema change made by another process, such as `php artisan migrate` during a deployment, is not visible to a running worker until its cache is cleared, so rows can be returned under the old column names for up to `prepared_reads_ttl` seconds. Restart long-running workers (Octane, queue workers) after migrating, or call `DB::connection()->flushPreparedReads()`. If application code keeps the PDO returned by `getPdo()` and later runs DDL or `USE` through it, call `flushPreparedReads()` afterwards. To skip the extra `use` query after a MySQL connection is opened, set the existing `use_db_after_connecting` key to `false`; the database is already selected through the DSN.

Rebuild cached configuration and restart long-running workers after changing settings.

## Compatibility

FastLara retains the original public API, namespaces and compatible Composer dependency requirements. Compatibility and request isolation are core requirements, and optimizations use conservative eligibility checks for custom behavior.

The upstream test suites and additional regression tests are retained.

## License

The underlying packages are available under the MIT license: [Framework](https://github.com/FastLara/framework/blob/13.x/LICENSE.md), [Octane](https://github.com/FastLara/octane/blob/2.x/LICENSE.md) and [Serializable Closure](https://github.com/FastLara/serializable-closure/blob/fastlara-2.x/LICENSE.md).

FastLara builds on the work of Taylor Otwell and the Laravel contributor community. It is an independent project and is not affiliated with or endorsed by Laravel.

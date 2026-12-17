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

These figures compare FastLara with Laravel 13.47.0 on the same machine, the same application and the same PHP settings. Each request goes through the real HTTP kernel with the default middleware, cached routes and config, one worker that boots once, PHP 8.3.6 with OPcache and no JIT, and an in-memory SQLite database. There is no web server or network database in these numbers. Each figure is the median of three runs, and run-to-run noise is about 10 to 15 percent.

| Request | Laravel 13.47 | FastLara | Faster by |
| --- | ---: | ---: | ---: |
| JSON hello | 235 µs | 105 µs | 2.2x |
| One raw query, JSON | 275 µs | 107 µs | 2.6x |
| `find()` and a JSON resource | 494 µs | 211 µs | 2.3x |
| 50 rows with eager loading and resources | 4,077 µs | 1,079 µs | 3.8x |
| Validated POST | 581 µs | 208 µs | 2.8x |
| Validated POST and insert | 1,005 µs | 413 µs | 2.4x |
| Web page, file sessions | 1,217 µs | 328 µs | 3.7x |
| 404 | 246 µs | 87 µs | 2.8x |

The same scenarios against a real MySQL 8.0 server on the loopback interface show a smaller but still clear gap. These figures are PHP CPU time per request, which leaves out time spent waiting for the database. Median of three runs, 1,500 requests each.

| Request | Laravel 13.47 | FastLara | FastLara with `FASTLARA_PREPARED_READS=1` |
| --- | ---: | ---: | ---: |
| One raw query, JSON | 541 µs | 211 µs | 233 µs |
| `find()` and a JSON resource | 897 µs | 467 µs | 413 µs |
| 50 rows with eager loading and resources | 4,818 µs | 1,425 µs | 1,419 µs |
| Validated POST and insert | 1,321 µs | 829 µs | 852 µs |

Prepared reads help `find()` by about 12 percent on MySQL and make no measurable difference elsewhere, and the raw query is slightly slower with them, so they stay off by default. Because every query also waits on the network and on MySQL, the wall-clock gain per request is smaller than these CPU figures suggest.

Under Octane with FrankenPHP (one core for the server, MySQL on a second core, the load generator on two others, two workers, 30 seconds per route at 32 connections), the same application gave these results. Laravel 13.x ran on the stock Octane package, the other two on the Octane fork in `visrah/octane`:

| Route | Laravel 13.x (`bc2c3c7`) | FastLara `327c3ce` | Current |
| --- | ---: | ---: | ---: |
| JSON hello | 1,169 req/s | 1,740 req/s | 1,631 req/s |
| `find()` and a JSON resource | 729 req/s | 851 req/s | 949 req/s |
| One raw query | 898 req/s | 1,094 req/s | 1,107 req/s |
| 50 rows with eager loading | 169 req/s | 187 req/s | 413 req/s |

Hello is not clearly better than the earlier FastLara release under Octane. Two repeats of it gave 1,617 and 1,491 req/s for the earlier release and 1,704 and 1,713 for the current code.

A 21 minute run of a mixed load (45 percent `find()`, 25 percent hello, 15 percent raw query, 15 percent 50-row list) on the current code under Octane served 1,064,933 requests, an average of 845 req/s, with no errors, a 99th percentile latency of 55 ms and memory at about 141 MB with no recycling of workers.

Octane's 40 `RequestReceived` listeners cost about 240 µs per request on hello, which is more than the framework kernel itself. With them removed, as a diagnostic only, hello went from 1,698 to 2,842 req/s. Most of that is the listener work, not the event dispatcher. The largest single item is freeing the previous request's cloned application, and the router listener grows with the number of routes because it resets every route's container on each request (about 7 µs for 114 routes, 30 µs for 514 and 83 µs for 1,514). Do not leave the log channel set to `null` through `LOG_CHANNEL=null`: the value is read as an empty channel name and every request then builds an emergency logger, which costs about 60 µs per request.

A bare FrankenPHP worker that returns a fixed string reaches about 15,000 req/s on the same core.

A Blade page that extends a layout, renders 40 anonymous components with `@props`, a 40-row `@include` loop and a navigation loop (array sessions, in process, PHP CPU per request) took about 3,200 µs on Laravel 13.x, about 2,000 µs on the earlier FastLara release and about 1,650 µs now. With file sessions the same page is much slower, because the file session handler scans the whole session directory for expired sessions on a share of requests, and the cost grows with the number of session files.

Octane itself costs a lot per request here. The same application in a plain FrankenPHP worker (boot once, then `Kernel::handle()` for each request, no Octane) on the same core gave:

| Route | Laravel 13.x (`bc2c3c7`) | FastLara |
| --- | ---: | ---: |
| JSON hello | 2,306 req/s | 3,685 req/s |
| `find()` and a JSON resource | 821 req/s | 1,371 req/s |
| One raw query | 1,162 req/s | 1,821 req/s |
| 50 rows with eager loading | 174 req/s | 513 req/s |

Against the FastLara release this work started from (`327c3ce`), the current code gives, on the same plain worker and the same core (20 seconds per route):

| Route | FastLara `327c3ce` | Current |
| --- | ---: | ---: |
| JSON hello | 2,594 req/s | 3,814 req/s |
| `find()` and a JSON resource | 997 req/s | 1,392 req/s |
| One raw query | 1,338 req/s | 1,858 req/s |
| 50 rows with eager loading | 171 req/s | 511 req/s |

In process on MySQL (PHP CPU per request, median of three), the same comparison is 396 to 228 µs for the raw query, 723 to 501 µs for `find()`, 5,512 to 1,618 µs for the 50-row list and 1,017 to 834 µs for a validated POST with an insert.

The 21 minute mixed run in this mode served 1,462,465 requests at an average of 1,161 req/s with no errors, a 99th percentile of 45 ms and memory growing from 128 MB to 141 MB. So on one core a route that does no database work can pass 3,000 req/s with FastLara in a plain worker, and the mixed load with a database reached about 1,160 req/s. The mix is dominated by the 50-row list, so an application with lighter queries will land higher. Upstream ran the same 21 minute mix at 612 req/s (771,754 requests, no errors, 99th percentile 81 ms, memory flat at 139 MB), so FastLara served about 1.9 times as many requests.

On a single CPU, 3,000 requests per second leaves about 330 µs for the whole request, including the web server and the database. Of the routes above, plain JSON, a single raw query, `find()` with a resource and a validated POST fit inside that in PHP alone. A page that loads 50 rows with eager loading does not, at roughly 900 requests per second per core. Your own code, the database and the web server come on top of these figures.

The web page figure depends on the disk. FastLara rewrites session and file cache entries in place under a lock, which is about 180 µs faster per write than Laravel's rewrite on ext4. Cookie, array or Redis sessions do not need that change.

An earlier version of this page claimed 8.3x higher throughput in a Chirper benchmark. That number compared against a historical baseline that was run with different runtime settings, and it was the peak of an overload window, so it is not a fair measure of the framework alone and has been removed. Part of any gap between two setups comes from the runtime (worker mode, OPcache settings), which Laravel can use as well. Measure your own application with both frameworks on the same machine and at a fixed request rate before you decide.

### Runtime settings

- Use a persistent worker (Octane with FrankenPHP or Swoole) for high request rates. A fresh PHP-FPM request costs about 1.1 ms in boot work alone, even with every cache warm, so it cannot reach 1,000 requests per second on one core.
- Do not enable `opcache.jit=tracing` on PHP 8.3.6, with FastLara or with Laravel. That PHP version has an engine bug in tracing JIT that can leave a local variable undefined after a recursive call, and a second one that can crash the process. Both were reproduced in small scripts that contain no framework code. Run without JIT, or test `opcache.jit=function` carefully. Check PHP 8.4 and later yourself before using JIT there.

### Collections, cursors and queries

CPU time per call in microseconds on 1,000 array rows (collections) or a MySQL table (queries), PHP 8.3.6, one core, best of three runs, upstream Laravel 13.47 against current FastLara:

| Call | Laravel | FastLara |
| --- | ---: | ---: |
| `where('g', '>', 5)` | 823 | 132 |
| `contains('id', 999)` | 780 | 106 |
| `pluck('name', 'id')` | 309 | 56 |
| `sortBy('v')` | 291 | 135 |
| `sortBy([['g', 'asc'], ['v', 'desc']])` | 11,255 | 1,689 |
| `groupBy('g')` | 355 | 134 |
| `sum('v')` / `avg('v')` | 302 / 335 | 93 / 85 |
| `unique('name')` | 585 | 255 |
| `User::limit(50)->get()` | 505 | 169 |
| `limit(20)->with('posts')->get()` | 9,335 | 1,978 |
| `cursor()` over 200 rows | 2,549 | 687 |
| `lazy(50)` over 200 rows | 2,515 | 822 |
| `chunk(50)` over 200 rows | 2,084 | 681 |

`map`, `filter`, `reduce`, `each`, `chunk` and the lazy collection pipelines were already as fast as PHP closures allow, and show no difference from upstream. Every changed method was compared with upstream on mixed values (numeric strings, null, booleans, enums, objects) and returns the same results.

### Blade `@props` and Octane route containers

`@props` is not a Blade hotspot. The code it compiles to costs about 1.2 µs per component in isolation, so 40 components spend about 50 µs of a 1,700 µs page. A rewrite that moved the work into one static call measured slower (1.5 µs) and made no difference to the page, so it was not kept. A CPU profile of the 40-component page with warm compiled views is flat: HTML escaping is about 10 percent, the rest is spread over many small calls in the view factory, none above 3 percent.

On the Octane side, `visrah/octane` has a new `octane.refresh_route_containers` option (default `true`). Setting it to `false` skips the per-request loop that hands every route the new application instance, because the router already does that for the matched route when it dispatches. With 1,500 uncached routes and `/api/hello` on one core, three paired runs gave 1,230, 1,096 and 1,194 req/s with the loop and 1,416, 1,372 and 1,525 without it. With cached routes the loop is short and the gain is small. Keep it `true` if your code runs routes it fetched from the route collection itself.

### Where the time goes compared with plain PHP

One core for FrankenPHP, `/api/hello`, 32 connections, no JIT:

| What runs | Req/s | Per request |
| --- | ---: | ---: |
| A plain PHP file in a FrankenPHP worker, echoing the JSON | 12,100 | 83 µs |
| FastLara, HTTP kernel in a plain worker | 4,240 | 236 µs |
| FastLara under Octane | about 1,700 | about 590 µs |

So a bare PHP script is about 3 times faster than the framework kernel and about 7 times faster than Octane. The server and PHP's request handling already take 83 µs before any application code runs. Of the roughly 150 µs the kernel adds, routing, the global middleware stack and terminate each take 15 to 35 µs, and a CPU profile shows no single call above 6 percent. Octane adds about 350 µs on top. In-process, with a null client so that nothing else is measured, a request through Octane's worker takes about 355 µs against about 137 µs for the kernel alone. Dropping every request listener except the request swap takes it to 187 µs, so the listeners cost about 190 µs: the 21 `GiveNewApplicationInstanceTo*` listeners about 120 µs (most of that is freeing the previous request's application copy, which cannot be avoided), the `Flush*` listeners about 65 µs, and the four listeners for packages that are not installed about 18 µs. Calling Octane's own listeners directly instead of resolving them from the container on every dispatch saves about 9 to 25 µs per request (about 4 percent). The rest is the work the listeners do to keep requests isolated from each other.

### What to remove or change in your application

These need no framework change and each one removes work that every request pays for. The figures are the ones measured above.

- **Global middleware you do not use.** Each one costs about 4 µs. A JSON API that never reads form input can drop `TrimStrings`, `ConvertEmptyStringsToNull` and `ValidatePostSize`, and `HandleCors` if it serves one origin.
- **Octane listeners you do not need.** The list is `octane.listeners` in `config/octane.php`. The `Flush*` listeners cost about 65 µs together, and the four listeners for Livewire, Inertia, Scout and Socialite about 18 µs. Remove the ones for features your application does not use. Keep the `GiveNewApplicationInstanceTo*` listeners and `GiveNewRequestInstanceToApplication`, because they keep requests apart.
- **`octane.refresh_route_containers` set to `false`** when you have many routes and do not run routes you fetched from the route collection yourself.
- **Cached routes, config and events** (`route:cache`, `config:cache`, `event:cache`).
- **`app.maintenance.cache_seconds`** in a long-running worker, about 7 µs per request.
- **Array, Redis or database sessions** instead of files for pages that render Blade.
- **`with()` and selected columns** for related data, and `cursor()`, `lazy()` or `chunk()` for large result sets.
- **Plain `@include` or inline markup** where a component adds nothing, since each component costs about 8 to 14 µs.

### PHP 8.6

The full unit suite (every non-integration directory) was run on PHP 8.6.0 for both trees. Each ran 545 failing tests, all environmental (no Redis server, AWS, Mercure, root user and similar), and none fail only on FastLara. In-process CPU per request on PHP 8.6.0 (ZTS build bundled with FrankenPHP, OPcache on, one core, array sessions), upstream Laravel 13.47 against current FastLara:

| Route | Laravel, no JIT | FastLara, no JIT | Laravel, tracing JIT | FastLara, tracing JIT |
| --- | ---: | ---: | ---: | ---: |
| hello (µs) | 306 | 138 | 263 | 64 |
| 404 (µs) | 343 | 157 | 239 | 95 |
| Blade page, 40 components (µs) | 3,499 | 1,952 | 3,011 | 1,634 |

Tracing JIT showed no wrong results or crashes on 8.6 in these runs. Under Octane on FrankenPHP (one core, two workers, `/api/hello`), `opcache.jit=tracing` gave 1,618 and 1,486 req/s against 1,170 and 1,182 without JIT; `opcache.jit=function` was slower than no JIT (1,111 and 1,058). A 100 second run with tracing JIT served 128,295 requests with no errors, p99 46 ms and workers at about 120 to 150 MB. A plain FrankenPHP worker running the HTTP kernel (no Octane) showed no gain from tracing JIT in a later run: 3,817 and 3,622 req/s against 4,234 and 4,253 without it, so treat the Octane gain as unconfirmed. The ZTS build is slower than the NTS 8.3 figures above, so compare columns within this table only. Test JIT on your own application before turning it on.
- Set `opcache.validate_timestamps=0` in production and run `config:cache`, `route:cache`, `event:cache` and `view:cache`.
- Avoid file sessions on a busy server. Use cookie or Redis sessions, or stateless API routes.
- Do not check a bcrypt password on every request. A cost 12 check takes about 200 ms. Use a fast hash for API tokens.
- Memory stayed flat over 20,000 requests on the routes tested. A worker needs about 10 to 15 MB beyond the framework, so 2 GB is not the limit.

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
| `FASTLARA_PREPARED_READS=1` | Reuses up to 16 native prepared statements per eligible MySQL or SQLite connection, with fresh execution and bindings on every read. It is on by default when the app runs under Octane (`LARAVEL_OCTANE` is set); set `FASTLARA_PREPARED_READS=0` or `prepared_reads => false` to turn it off. Elsewhere it stays off. |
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
| `prepared_reads` | MySQL, SQLite | Same as `FASTLARA_PREPARED_READS`. `false` also turns off the Octane default. MySQL also needs `PDO::ATTR_EMULATE_PREPARES => false` in `options`. |
| `join_statements` | MySQL, SQLite | Same as `FASTLARA_JOIN_STATEMENTS`. |
| `prepared_reads_limit` | MySQL, SQLite | Cached statements per connection, default `16`. Each one holds a server-side statement, counted against MySQL's `max_prepared_stmt_count`. If that limit is hit, the cache is cleared and the statement is prepared again once. |
| `prepared_reads_ttl` | MySQL, SQLite | Maximum age of the cache in seconds, default `300`. When it is reached, the next read clears the cache and prepares its statement again. `0` turns the limit off. |
| `single_round_trip_reads` | PostgreSQL | Sends eligible `select` queries outside transactions in one round trip instead of prepare, execute and close. Also reads `FASTLARA_PG_SINGLE_READS`. |

The cache of prepared reads is kept across inserts, updates, deletes and transactions run by the framework. It is cleared by every other statement on the connection, whichever method sends it: DDL, `USE`, `SET`, `CALL`, `PRAGMA`, `SHOW`, several statements in one string, and anything passed to `unprepared()`. It is also cleared on every call to `getPdo()`, `getReadPdo()` or `getRawPdo()` from application code, by `setPdo()`, `setReadPdo()` and reconnects, after each migration that runs in the same process (for every connection opened in that process), and when attributes of a PDO handed out by `getPdo()` are changed.

A cached statement keeps the column names it had when it was prepared. A schema change made by another process, such as `php artisan migrate` during a deployment, is not visible to a running worker until its cache is cleared, so rows can be returned under the old column names for up to `prepared_reads_ttl` seconds. Restart long-running workers (Octane, queue workers) after migrating, or call `DB::connection()->flushPreparedReads()`. If application code keeps the PDO returned by `getPdo()` and later runs DDL or `USE` through it, call `flushPreparedReads()` afterwards. To skip the extra `use` query after a MySQL connection is opened, set the existing `use_db_after_connecting` key to `false`; the database is already selected through the DSN.

Other settings are off by default and change behavior only when you turn them on:

| Setting | Description |
| --- | --- |
| `session.lazy_write` (`SESSION_LAZY_WRITE`) | When a request leaves the session unchanged, only refresh its lifetime instead of writing the payload again. Works with the file, cache (including Redis) and database drivers. If two requests change the same session at once, the last write wins either way. |
| `session.skip_unchanged_xsrf_cookie` | Do not send the XSRF cookie again when its value has not changed. The cookie's expiry then no longer moves forward on each response. |
| `app.maintenance.cache_seconds` | Reuse the result of the maintenance mode file check for this many seconds in a long-running worker. `php artisan down` can take that long to apply. |
| `queue.interruption_poll_interval` | Check the restart signal and paused queues at most once per this many seconds instead of after every job. |
| Redis queue connection `migration_interval` | Move delayed and expired jobs at most once per this many seconds instead of on every pop. |

Rebuild cached configuration and restart long-running workers after changing settings.

## Compatibility

FastLara retains the original public API, namespaces and compatible Composer dependency requirements. Compatibility and request isolation are core requirements, and optimizations use conservative eligibility checks for custom behavior.

The upstream test suites and additional regression tests are retained.

## License

The underlying packages are available under the MIT license: [Framework](https://github.com/FastLara/framework/blob/13.x/LICENSE.md), [Octane](https://github.com/FastLara/octane/blob/2.x/LICENSE.md) and [Serializable Closure](https://github.com/FastLara/serializable-closure/blob/fastlara-2.x/LICENSE.md).

FastLara builds on the work of Taylor Otwell and the Laravel contributor community. It is an independent project and is not affiliated with or endorsed by Laravel.

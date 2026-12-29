# Laravel Observability Log

A set of sensors that emit structured entries through Laravel log channels. Whatever log driver you use (stack, Axiom, Better Stack, Papertrail, stderr) doubles as your observability pipeline, and the package's own [`observability-log` driver](#export) sends the entries as OpenTelemetry log records.

Ships seven sensors today (`RequestSensor`, `ExceptionSensor`, `JobSensor`, `CommandSensor`, `ScheduledTaskSensor`, `OutgoingHttpSensor`, `ClientSensor`), with more on the [roadmap](#roadmap).

Fields that have an [OpenTelemetry name](#opentelemetry-names) are written under it by default. On top of the sensors, each off until switched on: [trace context](#trace-context) made by the package, a [field list](#field-list) that pins what an entry may carry, and [your own lines and alerts](#your-own-lines-and-alerts) through the same pipeline. The conventions behind them are written down in [docs/convention.md](docs/convention.md).

## Design philosophy

- **Lean defaults.** Every sensor ships with the fields most useful for filtering and aggregation, nothing more.
- **Opinionated top-level keys.** Common filter fields are promoted out of nested structures so dashboard queries hit a single key.
- **Richer collection via config.** Header capture, structured stack traces with argument values, slow query capture, and similar are opt-in.
- **Defaults surface what needs action.** Entries representing a failure (failed job attempts, non-zero command exits, failed scheduled tasks, 5xx responses, unhandled exceptions) log at `failed_level` (default `error`); routine traffic uses `level` (default `info`).

## Installation

```bash
composer require devtime-ltd/laravel-observability-log
```

## Quick start

Enable the whole package with one env var:

```env
OBSERVABILITY_LOG_CHANNEL=axiom
```

This tells every sensor to log to the `axiom` channel. Set comma-separated values (e.g. `axiom,betterstack`) to log to multiple channels via `Log::stack()`. To log to different channels per sensor, publish the config and set each sensor's `channel` key to a literal value or a dedicated env var of your choosing.

Then register the request middleware in `bootstrap/app.php`:

```php
use DevtimeLtd\LaravelObservabilityLog\RequestSensor;

->withMiddleware(function (Middleware $middleware) {
    $middleware->prepend(RequestSensor::class);
})
```

`ExceptionSensor` and `JobSensor` are registered automatically; no bootstrap change required.

Publish the config file to customise defaults:

```bash
php artisan vendor:publish --tag=observability-log
```

### Enabling and disabling sensors

Each sensor's `channel` is its on/off switch. Set it to `null` to silence one sensor; the underlying queue, console, and exception listeners stay registered but skip emission. Example, keep request and exception logging, drop job logging:

```php
'jobs' => [
    'channel' => null,
    // ...
],
```

### Shared defaults

The package defines a handful of keys at the top level of the config that every sensor inherits. Override per sensor by setting the same key inside that sensor's section.

```php
return [
    'channel' => env('OBSERVABILITY_LOG_CHANNEL'),
    'level' => 'info',
    'failed_level' => 'error',
    'failures_only' => false,
    'capture_headers' => env('OBSERVABILITY_LOG_CAPTURE_HEADERS', false),
    'db_collect_queries' => true,
    'db_slow_query_threshold' => 100,
    'db_slow_queries_max_count' => 100,
    'resolve_ip' => null,
    'obfuscate_ip' => null,
    // ...
];
```

`level` is the default for every entry. `failed_level` is used instead when a sensor emits an entry with `status: failed` (a failed job attempt, a non-zero command exit, a failed scheduled task), on `RequestSensor` for 5xx responses, on `OutgoingHttpSensor` for 5xx responses and connection failures, and on every `ExceptionSensor` entry (every unhandled exception is considered a failure). `failures_only` drops routine "success" entries across every sensor that has a failure bucket; useful when log volume is high and only error traffic is interesting. `capture_headers` applies to the request, exception, and outgoing HTTP sensors. The `db_*` keys only apply to sensors that track DB stats (request, job, command, scheduled task). The `resolve_ip` and `obfuscate_ip` keys only apply to sensors that capture an IP (request and exception); see [IP resolution and obfuscation](#ip-resolution-and-obfuscation).

> **`php artisan config:cache` and callables:** Laravel serialises the cached config via `var_export`, which cannot encode closures. Any config value that is a `Closure` (the `resolve_ip`, `obfuscate_ip`, and `trace_id` keys all accept callables) will throw `LogicException: Your configuration files are not serializable.` when caching is enabled. Use one of these cache-safe forms instead:
>
> - Static method array: `[ObfuscateIp::class, 'levelTwo']` (the method must be `public static`)
> - Static method string: `'App\Support\ResolveClientIp::resolve'`
>
> Note that invokable classes (objects with `__invoke`) are not cache-safe in this slot: `is_callable('App\Support\ResolveClientIp')` is false (PHP does not auto-instantiate from a class string), and `var_export` cannot cleanly serialise the instance. If you need an invokable or any other closure-based resolver, skip the config slot and wire it at runtime in `AppServiceProvider::boot()` via the sensor's `extend()` / `using()` callbacks.

## Request sensor

`RequestSensor` is a middleware that logs structured request data (method, URL, status, duration, DB query stats, memory) to the configured channel.

### Logged fields

Fields are written under the names in the first column. The older names are written instead when `naming` is `legacy`; see [OpenTelemetry names](#opentelemetry-names).

| Field                       | Older name      | Description                                                            |
| --------------------------- | --------------- | ---------------------------------------------------------------------- |
| `http.request.method`       | `method`        | HTTP method                                                            |
| `url.full`                  | `url`           | Full URL                                                               |
| `url.scheme`                | `scheme`        | `http` or `https`                                                      |
| `server.address`            | `host`          | Host header value                                                      |
| `url.path`                  | `path`          | Request path, with its leading slash (the older field has none)        |
| `url.query`                 | `query_string`  | Raw query string without the leading `?`, omitted when empty           |
| `laravel.route.name`        | `route`         | Named route (if any)                                                   |
| `http.route`                | `route_pattern` | URI template of the matched route (`/users/{user}`), null for a fallback route. The older field is written only with [`fields.enforce`](#field-list) on |
| `route_params`              |                 | Route parameters (raw values, pre-binding)                             |
| `action`                    |                 | Controller action or closure marker, omitted when unavailable          |
| `http.response.status_code` | `status`        | Response status code                                                   |
| `content_type`              |                 | Response Content-Type                                                  |
| `http.response.body.size`   | `response_size` | Response body size in bytes                                            |
| `redirect_to`               |                 | `Location` header on redirect responses (see [Redirect target](#redirect-target)) |
| `user.id`                   | `user_id`       | Authenticated user ID (null if guest)                                  |
| `client.address`            | `ip`            | Client IP (resolution and masking, see [below](#ip-resolution-and-obfuscation)) |
| `user_agent.original`       | `user_agent`    | User-Agent header value                                                |
| `referer`                   |                 | Referer header value                                                   |
| `duration_ms`               |                 | Total request time in milliseconds                                     |
| `memory_peak_mb`            |                 | Peak memory usage                                                      |
| `db_query_count`            |                 | Number of database queries                                             |
| `db_query_total_ms`         |                 | Total time spent in database queries                                   |
| `db_slow_queries`           |                 | Queries exceeding the slow query threshold                             |
| `headers`                   |                 | Full header map when capture is enabled (see [Header capture](#header-capture)) |
| `trace_id`                  |                 | Correlation id when resolvable (see [Trace ID](#trace-id))             |

### Options

```php
'requests' => [
    'message' => 'http.request',
],
```

Inherits the shared `channel`, `level`, `failed_level`, `failures_only`, `capture_headers`, `db_*`, `resolve_ip`, and `obfuscate_ip` defaults; override any of them by setting the same key inside this section.

### IP resolution and obfuscation

Both `resolve_ip` and `obfuscate_ip` are read from the package's top-level config and inherited by every sensor that captures a client IP (request, exception). Override per-sensor by setting the same key inside that sensor's section. `resolve_ip` runs first; `obfuscate_ip` runs on the resolved value.

#### `resolve_ip`

Override Laravel's `$request->ip()` when the client IP arrives via a custom header chain that trusted-proxy handling does not cover:

```php
'resolve_ip' => [App\Support\ResolveClientIp::class, 'resolve'],
```

Signature: `fn (Illuminate\Http\Request $request): ?string`. If it returns `null`, an empty string, a non-string value, or throws, the package falls back to `$request->ip()` (and logs the throw via `Log::error`). The package only invokes the callable with the documented argument list; callables that declare more parameters than the signature will raise `ArgumentCountError` and fall back the same way.

#### `obfuscate_ip`

Mask the resolved IP using the built-in `ObfuscateIp` class:

| Method       | IPv4 example (`198.51.100.123`) | IPv6  |
| ------------ | ------------------------------- | ----- |
| `levelOne`   | `198.51.100.0`                  | `/96` |
| `levelTwo`   | `198.51.0.0`                    | `/64` |
| `levelThree` | `198.0.0.0`                     | `/32` |
| `levelFour`  | `0.0.0.0`                       | `::`  |

```php
use DevtimeLtd\LaravelObservabilityLog\ObfuscateIp;

'obfuscate_ip' => [ObfuscateIp::class, 'levelTwo'],
```

Signature: `fn (?string $ip, ?Illuminate\Http\Request $request = null): ?string`. The request is passed for route-aware masking; one-arg callables like `fn (?string $ip) => 'redacted'` work too. Use the static-method forms listed in the [config:cache callout](#shared-defaults) to stay cache-safe.

`obfuscate_ip` is fail-closed: a `null`/non-string return or a throw collapses the logged `client.address` field (`ip` under the older names) to `null` rather than the unmasked value. The reasoning is that a misconfigured obfuscator should not silently leak the IP it was meant to hide. If you want the raw IP, leave `obfuscate_ip` unset.

### Redirect target

When the response is a redirect (`Response::isRedirect()`: 201/301/302/303/307/308), `redirect_to` carries the raw `Location` header value. Relative paths are not normalised. When `Location` is missing on a redirect status, `redirect_to` is emitted as `null`; on non-redirect statuses, the field is absent.

> **Note:** redirect targets sometimes embed short-lived secrets (S3 pre-signed URLs, OAuth `state`/`code`, signed routes). The value is already going to the client so logging it server-side adds no new external exposure, but log-pipeline secret scanners may still flag it. Drop or rewrite the field via `RequestSensor::extend()` if needed:
>
> ```php
> RequestSensor::extend(function ($request, $response, $entry) {
>     unset($entry['redirect_to']);
>     return $entry;
> });
> ```

### Customising the entry

`RequestSensor::extend/using/message` are static, set them in `AppServiceProvider::boot()`. `using()` replaces the default entry, `extend()` runs after it (so they compose). Pass `null` to revert any of them to the config default.

Hooks on every sensor always see and return the older names (`method`, `status`, `route`), whatever `naming` is set to. The rename happens after them, so the examples in this README use the older names.

```php
use DevtimeLtd\LaravelObservabilityLog\RequestSensor;

// Add or override fields on the default entry
RequestSensor::extend(function ($request, $response, $entry) {
    $entry['tenant_id'] = $request->header('X-Tenant-ID');
    return $entry;
});

// Replace the default entry. $measurements contains duration_ms,
// memory_peak_mb, and (when collection is on) db_query_count /
// db_query_total_ms / db_slow_queries.
RequestSensor::using(function ($request, $response, $measurements) {
    return [
        'method' => $request->method(),
        'path' => $request->path(),
        'status' => $response?->getStatusCode(),
        'duration_ms' => $measurements['duration_ms'],
    ];
});

// Customise the log message (string or callback).
RequestSensor::message(fn ($request, $response) => $request->is('api/*') ? 'api.request' : 'web.request');
```

## Exception sensor

`ExceptionSensor` hooks Laravel's exception reporter (`$handler->reportable(...)`) and emits a structured entry for every unhandled exception that Laravel would normally report. Registration is automatic through the service provider.

> **PII note:** `exception.message` (`message` under the older names) and each entry in `previous[]` is logged verbatim. Some exceptions embed user data (e.g. `PDOException` on a `UNIQUE` constraint may contain `Duplicate entry 'alice@example.com' for key 'users_email'`). Strip or hash via `ExceptionSensor::extend()` if needed.

### Logged fields

| Field                    | Older name | Description                                                     |
| ------------------------ | ---------- | --------------------------------------------------------------- |
| `exception.type`         | `class`    | Fully-qualified exception class                                 |
| `exception.message`      | `message`  | Exception message                                               |
| `code.file.path`         | `file`     | File where the exception was thrown                             |
| `code.line.number`       | `line`     | Line number in that file                                        |
| `php.exception.code`     | `code`     | Exception code                                                  |
| `exception.stacktrace`   | `trace`    | Stack trace (see [Trace format](#trace-format))                 |
| `previous`               |            | Up to 3 previous exceptions as `[class, message]`, when present |
| `http.request.method`    | `method`   | HTTP method, when a request is bound                            |
| `url.full`               | `url`      | Full URL, when a request is bound                               |
| `laravel.route.name`     | `route`    | Named route, when a request is bound                            |
| `user.id`                | `user_id`  | Authenticated user ID, when a request is bound                  |
| `client.address`         | `ip`       | Client IP, when a request is bound                              |
| `command`                |            | CLI command name, when running in console                       |
| `headers`                |            | Full header map when header capture is enabled                  |
| `trace_id`               |            | Correlation id when resolvable                                  |

### Trace format

By default the stack is a multi-line string in `exception.stacktrace` (`trace` under the older names), in the form of `getTraceAsString()` and built without arguments: every frame present, never an argument value, whatever `zend.exception_ignore_args` is set to. With `trace_args` on it is a structured array instead, and the field is `trace` under either naming.

Config controls:

```php
'exceptions' => [
    'trace' => true,                    // false to omit the field
    'trace_args' => false,              // true: structured array with arg values
    'trace_args_max_frames' => 50,      // null to disable the cap
    'trace_string_max_bytes' => 16384,         // null to disable the cap
    'previous_max_depth' => 3,          // null: unbounded, 0: omit, positive: cap
],
```

`trace_args` requires `zend.exception_ignore_args=Off` in `php.ini`; PHP strips arg values from `Throwable::getTrace()` when it is `On` (the PHP 7.4+ default).

When `trace_string_max_bytes` is hit, the string is cut at the last frame boundary and a `... [truncated at N bytes]` marker is appended. When `trace_args_max_frames` is hit, a `['truncated' => 'after N frames']` marker is appended to the array.

### Trace arguments

With `trace_args` on, each argument is cut down before it is written:

```php
'exceptions' => [
    'trace_args' => true,
    'trace_arg_names' => false,         // true: key arguments by parameter name
    'trace_arg_max_bytes' => 200,       // null or 0 to disable
],
```

- **Strings** longer than `trace_arg_max_bytes` are cut and end in `... [truncated at N bytes]`. The `fields.never.values` patterns are checked against the whole string first, so a secret cannot escape them by being cut in half. A long string a pattern fails to read (invalid UTF-8 under a `/u` pattern, for example) is replaced by its length.
- **Arrays** keep their first 10 items and three levels; the rest is counted (`['truncated' => '15 more items']`, `[array of 4]`). A call keeps its first 50 arguments. These limits are fixed.
- **Objects** are shown as their class name, and an Eloquent model as `{model, id}`.
- **Arguments marked `#[\SensitiveParameter]`** are written as `[redacted]`.

PHP reports arguments by position. Turn `trace_arg_names` on to key them by parameter name, so `fields.never.fields` can remove `password` from a call. Variadic and extra arguments keep their position, as does any argument whose name cannot be found, so the deny list cannot match those by name. A closure's arguments are named only when another frame in the trace was given that closure.

Under the `strict` preset with `fields.enforce` on, the sensor writes the trace without arguments whatever `trace_args` says, and `fields.add` cannot bring them back.

### Fingerprint

Set `exceptions.fingerprint` to add a `fingerprint` field for grouping: 16 lowercase hex characters from the exception class, and the file and function it came from. That place is the first frame in the application's own code, leaving out `vendor/`, compiled Blade views, `artisan` and `public/index.php`; when there is none, it is where the exception was thrown. The path is taken relative to the application's base path and the line number is not used, so the value is the same on every server and holds when code above it moves. Two throws of one class from the same function share a fingerprint. So do throws from different closures in one class (or, outside a class, one file) before PHP 8.4, which is when a closure's name began to say which function declared it; that also means a fingerprint inside a closure changes once on the move to 8.4.

### Query bindings

A failed query's exception message holds the bound values, so a name or an email address being saved reaches `exception.message`. Laravel 12 always does this; Laravel 13 does unless the connection sets `mask_bindings_in_exception_messages`, where the installed release has that option. `exceptions.query_bindings` decides what is written:

- **`mask`** writes a placeholder for every value.
- **`show`** writes the message as Laravel wrote it.
- **`named`** writes a value unless its column is banned or cannot be told from the query, or an equal value was left out elsewhere in the message. The values are read from the exception, so the connection's own masking does not hide them.

Unset, it is `mask` while `fields.enforce` is on, and otherwise what the older `exceptions.mask_query_bindings` says: `true` is `mask` and `false`, the default, is `show`. A value set here is kept to whether or not `fields.enforce` is on, and one the package does not know counts as `mask`.

```php
'exceptions' => [
    'query_bindings' => 'named',
    'query_bindings_safe' => [
        'orders' => '*',
        'users' => ['id', 'status', 'created_at'],
    ],
    'query_bindings_never' => ['email', 'users.name'],
],
```

```text
SQLSTATE[HY000]: ... (Connection: mysql, ..., SQL: insert into users (status, email) values ('new', ?))
```

- **`query_bindings_safe`** maps a table to `*`, for every column, or to a list of its columns. When it is not empty, a value is shown only when its column is safe, so a table that is not listed shows none. The keys are table names, with or without the connection's prefix, and not model classes. A plain entry beside them is a column name that is safe in every table, or `table.column`. An asterisk stands for every table as well: `'*' => ['id']` and `*.id` are the plain name `id`, and `'*' => '*'` and `*.*` make every column of every table safe; a lone `*` counts for nothing here. A table whose name is only digits is written as `2024.*` or `2024.column`, because PHP turns such a key into a number.
- **`query_bindings_never`** bans a column in every table (`email`) or in one (`users.name`). It takes the same forms, so `'users' => '*'` or `users.*` bans a whole table and `'users' => ['email']` some of its columns, and a table is named with or without the connection's prefix here too. `'*' => ['email']` and `*.email` are the plain name `email`, and `'*' => '*'`, `*.*` and a lone `*` ban everything, which is `mask`. It wins over the safe list.
- Names ignore case and read `-` as `_`, and a schema or database in front of a table is ignored.
- Where the table cannot be told (a column with no table in a join or a subquery, a derived table, an alias the query does not explain), a ban for any table applies and only a plain column name can make a value safe.
- An expression counts as every column in it: `concat_ws(' ', first_name, last_name) like ?` is banned if either is, and safe only if both are. A JSON path counts as its column, and is banned by any of its keys, as is a subscript such as `data['email']`.
- A value given to or compared with a function the package does not know is left out. It knows the common ones for text, dates, numbers, full text and JSON, with or without a schema in front of the name.
- A JSON object or list is left out when a key in it is banned, at any depth. A value given to a function that builds JSON is shown only when the key it goes with can be read and is allowed. A key or path in the query is read only when it is a plain string: one with an escape, a doubled quote or a prefix, in hexadecimal, or put together from parts, cannot be told, and what goes with it is left out. The same holds for a path with an asterisk in it, which covers every key.
- A column that holds a serialised payload (a queued job, a session, a cache entry) should be banned or left off the safe list, since its contents are not read.
- A value left out in one place is left out wherever the same message has an equal one, whatever its case and any spaces, quotes, `%`, `_`, `+` or `*` around it, so a search over several columns does not show its term beside an allowed one. The strings inside a JSON value are compared too.
- A string or number written into the query is treated like a bound value. The numbers of a `limit` or `offset` and JSON paths are left as they are, and comments are removed. A value written without quotes reads as a name and stays. A name in double quotes with anything but letters, digits, `_` and `$` in it is taken for a value, unless a dot is beside it. As it may be a column after all, every value it shares an expression with is left out, and in the column list of an `insert` it is checked as a column name.
- Values are written with strings in quotes, and cut at `exceptions.trace_arg_max_bytes`. One that a `fields.never.values` pattern matches is left out if it would have to be cut.

Left out in every case: a value a query selects, one in a `case` outside an assignment or compared with a subquery, every value when the placeholders and bindings do not match up, and every value of a statement the package does not read, such as `merge`, `create` and `alter`. `mask` and `named` write at most the first 32 KB of a query, and stop at a quote that is never closed.

`ObservabilityLog::safeQueryTables()` returns the tables the safe list names, so an application can write a test that compares them with its schema and fails when a table has not been classified.

The setting covers every line that carries an exception: `error.exception` and its `previous` chain, `job.attempt`, `schedule.task`, exception objects on hand-written lines, the package's own error lines and what is exported.

The database's own words come before the query and can quote a value (`Duplicate entry 'alice@example.com' for key 'users_email'`). `show` leaves them as they are. `mask` replaces each value they quote. `named` does too, except where the text ties the value to a column that may be shown (`Incorrect integer value: 'abc' for column 'age'`, `Key (status)=(new) already exists`). In a message of a form the package does not recognise, in another language for instance, both replace every quoted string and everything in round brackets, and drop the excerpt of the query that follows `LINE 1:`. The same is done to every exception beneath a failed query in the `previous` chain. An exception that wraps one is the application's own, so its message is written as it stands.

Where it repeats, word for word, something of the failed query beneath it, only that copy is cleaned, as with Laravel's deadlock and view exceptions. That covers the message of the query, of a database exception and of any exception beneath the query, the driver's text in `errorInfo[2]`, and the query itself with or without its values (`getSql()`, `getRawSql()`); when the original is not kept as `previous`, or the copy is altered, the package cannot recognise it.

It does not reach everything:

- Text with no quotes or round brackets, such as a trigger's own message or SQLite's `no such column: x`, cannot be recognised as holding a value.
- In `insert ... select` the database's text ties a value to the column it was going into, not the one it came from.
- Laravel's own log line and any other reporter use the exception's original message, as do `using` and `extend` hooks that read it from the exception.
- With `trace_args` on, the bindings are also arguments of the database frames in `trace`.

### Report order

By default the sensor runs after the application's own report callbacks, so one that returns `false` (`$exceptions->report(fn (NoisyException $e) => false)`, or Laravel Cloud's error tracking with its default settings) stops the entry. Set `exceptions.report_first` to run ahead of them instead:

```env
OBSERVABILITY_LOG_EXCEPTIONS_REPORT_FIRST=true
```

The handler's `dontReport` list and exceptions with their own `report()` method are respected either way.

### Ignore list

Suppress specific exception classes (subclasses are matched via `is_a()`):

```php
'exceptions' => [
    'ignore' => [
        \Illuminate\Auth\AuthenticationException::class,
        \App\Exceptions\KnownBenignException::class,
    ],
],
```

Exception entries log at `failed_level` (default `error`) since every unhandled exception is considered a failure. Override via `observability-log.exceptions.failed_level` or the top-level `observability-log.failed_level`.

### Customising the entry

`ExceptionSensor` mirrors `RequestSensor`'s callback surface:

```php
use DevtimeLtd\LaravelObservabilityLog\ExceptionSensor;

// Replace the default entry
ExceptionSensor::using(fn (Throwable $e) => [
    'class' => get_class($e),
    'message' => $e->getMessage(),
    'fingerprint' => md5($e->getFile().$e->getLine()),
]);

// Add fields on top of the default entry
ExceptionSensor::extend(function (Throwable $e, array $entry) {
    $entry['git_sha'] = env('GIT_SHA');
    return $entry;
});

// Customise the log message
ExceptionSensor::message(fn (Throwable $e) => 'error.'.class_basename($e));
```

## Job sensor

`JobSensor` listens to Laravel's queue lifecycle events and emits two structured entries:

- `job.queued` when a job is dispatched (one entry per dispatch)
- `job.attempt` when a worker finishes (or fails) a single attempt (one entry per attempt, regardless of how it ended)

Registration is automatic through the service provider; no `bootstrap/app.php` change required.

> **Trace correlation:** `Context::add('trace_id', ...)` propagates across queue serialization, so a `trace_id` set during a request automatically appears on every job dispatched from that request and on every attempt of those jobs. See [Trace ID](#trace-id).

### Logged fields

#### `job.queued`

| Field          | Description                                                  |
| -------------- | ------------------------------------------------------------ |
| `class`        | Fully-qualified job class (or string form for raw queueing)  |
| `queue`        | Queue name                                                   |
| `connection`   | Queue connection name                                        |
| `job_id`       | Driver-assigned job id, when available                       |
| `payload_size` | Serialized payload size in bytes                             |
| `delay`        | Delay in seconds, omitted when zero or null                  |
| `trace_id`     | Correlation id when resolvable                               |

#### `job.attempt`

| Field               | Description                                                            |
| ------------------- | ---------------------------------------------------------------------- |
| `class`             | Resolved job class (handles wrapped/closure jobs)                      |
| `queue`             | Queue name                                                             |
| `connection`        | Queue connection                                                       |
| `job_id`            | Job id                                                                 |
| `attempt`           | Attempt number (1, 2, …)                                               |
| `max_tries`         | Configured max attempts, omitted when null                             |
| `status`            | `processed` or `failed`                                                |
| `duration_ms`       | Wall-clock time for the attempt                                        |
| `memory_peak_mb`    | Memory peak gained during the attempt window (delta from `memory_get_peak_usage()` at attempt start). Stays accurate on long-lived workers; may be 0 when the attempt did not push the process peak higher. |
| `db_query_count`    | Queries during the attempt, when query collection is on                |
| `db_query_total_ms` | Total query time during the attempt                                    |
| `db_slow_queries`   | Slow queries above threshold                                           |
| `exception.type`, `exception.message`, `code.file.path`, `code.line.number`, `php.exception.code` | The exception, when the attempt failed. Under the older names, one nested `exception` field: `{class, message, file, line, code}` |
| `trace_id`          | Correlation id when resolvable                                         |

### Options

```php
'jobs' => [
    'queued_message' => 'job.queued',
    'attempt_message' => 'job.attempt',
],
```

Inherits the shared `channel`, `level`, `failed_level`, `failures_only`, and `db_*` defaults. The `db_*` keys behave the same as on the request sensor, scoped per attempt. When `failures_only` is on, `job.queued` and `job.attempt` entries with `status: processed` are dropped; only failed attempts emit.

### Failed attempts

Each attempt produces exactly one `job.attempt` entry whether it succeeds, throws (and may retry), throws on the final attempt, or is failed manually via `$job->fail()`. `JobExceptionOccurred` and `JobFailed` are deduplicated so you never see two entries for the same attempt.

If a job throws and is permanently failed, you'll typically also see an `error.exception` entry from `ExceptionSensor`; the queue worker still reports the exception through Laravel's exception handler. Both entries share `trace_id` when one is resolvable.

### Customising the entry

`JobSensor::using/extend/message` mirror the other sensors. Callbacks receive the underlying queue event so you can branch on event type:

```php
use DevtimeLtd\LaravelObservabilityLog\JobSensor;
use Illuminate\Queue\Events\JobQueued;

// Add fields on top of the default entry (queued and attempt)
JobSensor::extend(function ($event, array $entry) {
    $entry['env'] = app()->environment();
    return $entry;
});

// Replace the default entry. $measurements is empty for JobQueued and
// includes duration_ms / memory_peak_mb / db_* for attempt entries.
JobSensor::using(function ($event, array $measurements) {
    if ($event instanceof JobQueued) {
        return [
            'fingerprint' => is_object($event->job) ? get_class($event->job) : (string) $event->job,
        ];
    }

    return [
        'class' => $event->job->resolveName(),
        'duration_ms' => $measurements['duration_ms'],
    ];
});

// Customise the log message
JobSensor::message(fn ($event) => $event instanceof JobQueued ? 'queue.dispatched' : 'queue.attempted');
```

## Command sensor

`CommandSensor` listens to Laravel's `CommandStarting` and `CommandFinished` events and emits one `console.command` entry per Artisan command invocation (success or failure). Registration is automatic through the service provider; no `bootstrap/app.php` change required.

### Logged fields

| Field               | Description                                                       |
| ------------------- | ----------------------------------------------------------------- |
| `command`           | Command name, e.g. `migrate`                                      |
| `exit_code`         | Integer exit code (0 on success)                                  |
| `status`            | `success` when `exit_code` is 0, otherwise `failed`               |
| `duration_ms`       | Wall-clock time for the command                                   |
| `memory_peak_mb`    | Memory peak gained during the command, delta from start           |
| `db_query_count`    | Queries during the command, when query collection is on           |
| `db_query_total_ms` | Total query time during the command                               |
| `db_slow_queries`   | Slow queries above threshold                                      |
| `trace_id`          | Correlation id when resolvable                                    |

### Options

```php
'commands' => [
    'message' => 'console.command',

    // Skip these command names entirely. Useful for noisy or
    // long-running commands.
    'ignore' => [
        // 'schedule:run',
        // 'queue:work',
    ],
],
```

Inherits the shared `channel`, `level`, `failed_level`, `failures_only`, and `db_*` defaults. When `failures_only` is on, only commands with a non-zero exit code emit.

### Common ignore list candidates

`schedule:run` fires every minute via cron and `queue:work` / `queue:listen` never finish under normal operation. Add them to `commands.ignore` if their entries would just be noise.

### Customising the entry

```php
use DevtimeLtd\LaravelObservabilityLog\CommandSensor;
use Illuminate\Console\Events\CommandFinished;

CommandSensor::extend(function (CommandFinished $event, array $entry) {
    $entry['env'] = app()->environment();
    return $entry;
});

CommandSensor::using(function (CommandFinished $event, array $measurements) {
    return [
        'command' => $event->command,
        'status' => $event->exitCode === 0 ? 'success' : 'failed',
        'duration_ms' => $measurements['duration_ms'],
    ];
});

CommandSensor::message(fn (CommandFinished $event) => 'cmd.'.$event->command);
```

## Scheduled task sensor

`ScheduledTaskSensor` listens to Laravel's `ScheduledTaskStarting`, `ScheduledTaskFinished`, `ScheduledTaskFailed`, and `ScheduledTaskSkipped` events and emits one `schedule.task` entry per scheduled task execution. Registration is automatic through the service provider.

`status` is one of `success`, `failed`, or `skipped`. A skipped entry is emitted when a task was due but a filter (e.g. `withoutOverlapping()`, `when(...)`, `skip(...)`) prevented it from running, so you can still see the schedule was evaluated. `failed` covers both thrown exceptions and non-zero exit codes from the underlying command.

### Background tasks

A `runInBackground()` scheduled command runs across three PHP processes: `schedule:run` kicks off the work and exits, the actual command runs detached, then `schedule:finish` fires the completion event in a fresh process. Because the three processes don't share state, `schedule.task` entries for background runs include the metadata (task, expression, status from the exit code) but not `duration_ms`, `memory_peak_mb`, or `db_*`.

If the background task is itself an Artisan command, [`CommandSensor`](#command-sensor) emits a `console.command` entry from the actual command process with all of those measurements. Correlate the two entries by command name (or set a `trace_id` via `Context::add` if you want explicit linking).

### Logged fields

| Field               | Description                                                                  |
| ------------------- | ---------------------------------------------------------------------------- |
| `task`              | Human-friendly task name (description if set, otherwise the built command)  |
| `expression`        | Cron expression                                                              |
| `timezone`          | Configured timezone, when set                                                |
| `status`            | `success`, `failed`, or `skipped`                                            |
| `run_in_background` | `true` if the task was scheduled with `runInBackground()`, otherwise `false` |
| `duration_ms`       | Wall-clock time for the task (omitted on `skipped`)                          |
| `memory_peak_mb`    | Memory peak gained during the task (omitted on `skipped`)                    |
| `db_query_count`    | Queries during the task, when query collection is on (omitted on `skipped`)  |
| `db_query_total_ms` | Total query time during the task                                             |
| `db_slow_queries`   | Slow queries above threshold                                                 |
| `exception.type`, `exception.message`, `code.file.path`, `code.line.number`, `php.exception.code` | The exception, when the task failed. Under the older names, one nested `exception` field: `{class, message, file, line, code}` |
| `trace_id`          | Correlation id when resolvable                                               |

### Options

```php
'schedule' => [
    'message' => 'schedule.task',
],
```

Inherits the shared `channel`, `level`, `failed_level`, `failures_only`, and `db_*` defaults. When `failures_only` is on, only `status: failed` entries emit; `success` and `skipped` are dropped.

### Customising the entry

```php
use DevtimeLtd\LaravelObservabilityLog\ScheduledTaskSensor;
use Illuminate\Console\Events\ScheduledTaskSkipped;

ScheduledTaskSensor::extend(function ($event, array $entry) {
    $entry['env'] = app()->environment();
    return $entry;
});

// Different message for skipped vs ran
ScheduledTaskSensor::message(fn ($event) => $event instanceof ScheduledTaskSkipped ? 'schedule.skipped' : 'schedule.ran');
```

## Outgoing HTTP sensor

`OutgoingHttpSensor` listens to the `Http` facade's `RequestSending`, `ResponseReceived`, and `ConnectionFailed` events and emits one `http.outgoing` entry per outgoing request (success or failure). Registration is automatic through the service provider; no `bootstrap/app.php` change required.

### Logged fields

| Field                       | Older name      | Description                                                            |
| --------------------------- | --------------- | ---------------------------------------------------------------------- |
| `http.request.method`       | `method`        | HTTP method                                                            |
| `url.full`                  | `url`           | Request URL (query string stripped by default, see [Query string](#query-string)) |
| `server.address`            | `host`          | Host portion of the URL                                                |
| `url.path`                  | `path`          | Path portion of the URL                                                |
| `url.query`                 | `query_string`  | Raw query string when `capture_query_string` is on, omitted otherwise  |
| `http.response.status_code` | `status`        | Response status code (omitted on connection failure)                   |
| `http.response.body.size`   | `response_size` | Response body size in bytes (omitted on connection failure)            |
| `duration_ms`               |                 | Total request time in milliseconds                                     |
| `exception.type`, `exception.message`, `code.file.path`, `code.line.number`, `php.exception.code` | `exception` | The exception, when the connection failed. The older field is nested: `{class, message, file, line, code}` |
| `headers`                   |                 | Full header map when `capture_headers` is enabled (redaction applies)  |
| `trace_id`                  |                 | Correlation id when resolvable                                         |

### Options

```php
'outgoing_http' => [
    'message' => 'http.outgoing',
    'capture_query_string' => false,
    'ignore_hosts' => [
        // 'login.example.com',
    ],
],
```

Inherits the shared `channel`, `level`, `failed_level`, `failures_only`, and `capture_headers` defaults. `failed_level` is used for 5xx responses and every `ConnectionFailed` entry; other status codes (1xx/2xx/3xx/4xx) use `level`. When `failures_only` is on, only 5xx responses and `ConnectionFailed` entries emit.

### Query string

By default `url.full` is emitted without its query string and the `url.query` field is omitted entirely (`url` and `query_string` under the older names). Outgoing query strings frequently embed API keys, OAuth params, or signed-URL secrets you may not want in your log pipeline, so stripping is the safer default. An `http`, `https`, `ws` or `wss` address quoted in the message of any exception loses its query string and fragment too, on every line that carries the message (`error.exception` and its `previous` chain, `job.attempt`, `schedule.task`). A user and password are removed from an address of any scheme in such a message (`redis://user:password@host`), and from the address of an outgoing request, whatever this setting says. A password that contains an unencoded slash, quote or space may not be recognised. With [`trace_args`](#trace-arguments) on, an address passed as an argument is written as it was passed. Flip `capture_query_string` to `true` to emit the full URL and surface the raw query as a separate field:

```php
'outgoing_http' => [
    'capture_query_string' => true,
],
```

### Ignore hosts

Skip outgoing requests to specific hosts entirely:

```php
'outgoing_http' => [
    'ignore_hosts' => ['login.example.com', 'metrics.example.com'],
],
```

Matching is case-insensitive and exact (no wildcards).

### Reducing volume

Outgoing HTTP can be very high volume. Two knobs:

```php
'outgoing_http' => [
    'channel' => null,        // disable the sensor entirely
    'failures_only' => true,  // only emit 5xx and ConnectionFailed entries
],
```

Both inherit their top-level defaults, so `OBSERVABILITY_LOG_CHANNEL=null` or top-level `failures_only => true` apply globally; the sensor-level keys override.

### Customising the entry

```php
use DevtimeLtd\LaravelObservabilityLog\OutgoingHttpSensor;
use Illuminate\Http\Client\Events\ConnectionFailed;

// Add fields on top of the default entry
OutgoingHttpSensor::extend(function ($event, array $entry) {
    $entry['env'] = app()->environment();
    return $entry;
});

// Replace the default entry. $measurements contains duration_ms
// (omitted on a ConnectionFailed that never saw a RequestSending).
OutgoingHttpSensor::using(function ($event, array $measurements) {
    if ($event instanceof ConnectionFailed) {
        return [
            'host' => parse_url($event->request->url(), PHP_URL_HOST),
            'error' => $event->exception->getMessage(),
        ];
    }

    return [
        'host' => parse_url($event->request->url(), PHP_URL_HOST),
        'status' => $event->response->status(),
        'duration_ms' => $measurements['duration_ms'],
    ];
});

// Customise the log message
OutgoingHttpSensor::message(fn ($event) => $event instanceof ConnectionFailed ? 'http.outgoing.failed' : 'http.outgoing');
```

## Client sensor

`ClientSensor` collects from the browser: unhandled JS errors, Core Web Vitals, named custom actions, and client-side pageviews for SPAs. Entries carry the trace ID of the request that rendered the page, so a browser error joins to its `http.request` entry, beside that request's own `duration_ms` and `db_query_count`.

It is the one sensor that opens a public write endpoint, so it does **not** inherit the top-level channel. Switch it on with its own env var:

```env
OBSERVABILITY_LOG_CLIENT_CHANNEL=axiom
```

The route is registered only while the sensor is on, so run `php artisan route:clear` after enabling it on an app that caches routes.

Then add the agent to your layout:

```blade
<head>
    @observabilityClient
</head>
```

The directive inlines a ~2 KB (gzipped) script and the config it needs. It exposes `window.observability` (`track`, `pageview`, `flush`, `captureError`) so a page with no build step can send entries:

```html
<button onclick="observability.track('copy', { field: 'countryCode' })">Copy</button>
```
 It renders nothing while the sensor is off, so it is safe to leave in a shared layout. Pass a CSP nonce or override the trace ID with an array: `@observabilityClient(['nonce' => $nonce])`.

### Logged fields

Four messages, each fixed rather than built from anything the browser sent.

| Message | Fields on top of the shared set |
| --- | --- |
| `client.error` | `exception.message`, `exception.type`, `exception.stacktrace`, `source`, `line`, `col`, `handled` (the first three are `error_message`, `error_type` and `stack` under the older names) |
| `client.vital` | `vital` (`LCP`, `CLS`, `INP`, `TTFB`, `FCP`), `value`, `rating` |
| `client.action` | `action`, `props` |
| `client.pageview` | `from`, `to`, `nav_type` (`load` or `spa`) |

`exception.type` is the error's own `name` (`TypeError`). A rejected promise whose reason has no name has no such type: its entry says `UnhandledRejection`, in `error_type` under either naming.

Every entry also carries these:

| Field | Older name | Description |
| --- | --- | --- |
| `kind` | | `error`, `vital`, `action` or `pageview` |
| `page_id` | | The page load the entry came from |
| `trace_id` | | The trace id of the request that rendered the page |
| `url.full` | `url` | The page's address |
| `url.path` | `path` | Path portion of the page's address, with its leading slash under either name |
| `host` | | Host portion of the page's address |
| `referrer` | | The page's referrer |
| `viewport` | | Size of the browser window, as `390x844` |
| `user_agent.original` | `user_agent` | User-Agent header value |
| `client.address` | `ip` | The visitor's IP, resolved and masked through the same `resolve_ip` / `obfuscate_ip` config as every other sensor |

Errors log at `failed_level`; the rest at `level`.

### Custom actions

Each `track()` call writes a `client.action` entry. Action names are allowlisted, so a stranger cannot write arbitrary strings into your log stream:

```php
'client' => [
    'actions' => ['copy', 'tab', 'field'],
],
```

An empty list accepts none, which is the default.

### Pageviews

Off by default: on a server-rendered site every page view already logs an `http.request`. Turn them on for an SPA, where client-side routing never reaches the server:

```php
'client' => [
    'collect' => ['error', 'vital', 'action', 'pageview'],
],
```

The agent emits the first pageview itself on `init()`, then one per `pageview()` call from your router. A Blade app that never turns the kind on cannot double-count what `http.request` already records.

### Options

| Key | Default | Notes |
| --- | --- | --- |
| `channel` | `env('OBSERVABILITY_LOG_CLIENT_CHANNEL')` | On/off switch. Does not inherit the top-level channel. |
| `path` | `_observability` | Where the browser POSTs. Registered outside the `web` group: `sendBeacon` cannot set headers, so there is no session or CSRF. |
| `middleware` | `['throttle:60,1']` | Applied to the posts. A browser's preflights get an allowance of their own, at the rate of the first numeric `throttle` listed here, or 60 a minute. |
| `collect` | `['error', 'vital', 'action']` | Kinds accepted. |
| `actions` | `[]` | Allowlist for custom action names. |
| `sample_rate` | `1.0` | Fraction of vitals and pageviews the browser sends. Applied client-side, so a sampled-out entry costs no request. |
| `max_body_bytes` | `8192` | Bodies over this are dropped before they are decoded. |
| `max_entries` | `20` | Batches over this are truncated. |
| `max_errors` | `10` | Most `client.error` entries one running page sends. The browser drops the rest without a request, and drops an error identical to the one it has just sent (same type, message and first stack frame), so an error thrown in a loop is sent once. |
| `stack_max_bytes` | `4096` | Cap on a reported stack. |
| `max_props` | `10` | Cap on action props. |
| `prop_max_length` | `200` | Cap on each prop's string value. |
| `allowed_origins` | `[]` | Other origins whose pages may post here. See [Reporting to another host](#reporting-to-another-host). |
| `classify_errors` | `false` | Adds `error_class` and `fingerprint`. See [Error class and fingerprint](#error-class-and-fingerprint). |
| `first_party_hosts` | `[]` | Hosts besides the page's own whose scripts count as yours when classifying. |
| `source_maps` | `null` | A directory of source maps, or a resolver class. See [Source maps](#source-maps). |
| `source_map_max_bytes` | `16777216` | A source map over this is not read. |
| `source_map_max_frames` | `20` | Most frames of one stack that are mapped. |
| `source_map_builds_per_request` | `2` | Most lookups one request builds. `0` leaves them all to the command. |
| `source_map_roots` | `[]` | What to take off the front of a source path. |

Whatever it decides, the endpoint answers `204` with no body, so it cannot be used to probe what an app collects.

### Browser package

For apps with a build step, the same agent ships on npm:

```bash
npm install @devtime-ltd/observability-client
```

```js
import { init, track } from "@devtime-ltd/observability-client";

init({ endpoint: "/_observability", collect: ["error", "vital", "action"], trace_id: traceId });

track("copy", { field: "countryCode" });
```

`captureError(error)` reports one you caught yourself. `flush()` sends the buffer early; it flushes on `visibilitychange` and `pagehide` on its own.

React:

```jsx
import { ObservabilityProvider, useTrack } from "@devtime-ltd/observability-client/react";

<ObservabilityProvider config={config}>
    <App />
</ObservabilityProvider>;

const track = useTrack();
```

Inertia, where visits change route without a server request:

```js
import { observeInertia } from "@devtime-ltd/observability-client/inertia";

observeInertia(config, { traceId: (page) => page.props.traceId });
```

Router events cannot read response headers, so share the trace ID from `HandleInertiaRequests::share()` and read it from the page props as above.

Both the npm build and the inlined script come from one TypeScript source, and CI fails if the committed `resources/client.min.js` does not match a fresh build.

### Reporting to another host

A page served from one host can report to the API on another. List the page's origins, and give the agent the address:

```php
'client' => [
    'allowed_origins' => ['https://app.example.com', 'https://*.example.com'],
],
```

```blade
@observabilityClient(['endpoint' => 'https://api.example.com/_observability'])
```

With the list empty, the default, the route looks at no origin and sends no headers of its own. With it set, a request from a listed origin is recorded and answered with `Access-Control-Allow-Origin` for that origin; one with no `Origin`, or the endpoint's own, is recorded as before; any other origin gets the usual empty 204 and nothing is recorded. The path also answers the browser's preflight. Credentials are never allowed, and the agent sends none to another host. A wildcard stands for exactly one label, and the list can also be given as one comma-separated string. A page on the endpoint's own host counts as same-origin whatever scheme the application believes it is served on. If the application's own CORS middleware covers the ingest path, its headers win.

### Under a strict content security policy

Where inline script is forbidden, load the agent as a file:

```blade
@observabilityClient(['external' => true])
```

This renders a deferred `<script src>` with the config in a data attribute. The file is served from `{client.path}/client.js` with a content hash in its address and a year's cache lifetime; the route exists while the client sensor is on.

### Apps and other clients

The ingest accepts a few optional fields on every entry, each validated and capped, and each logged only when sent: `platform` (`web`, `ios` or `android`), `app_version`, `app_build`, `update_id`, `os_version`, `device_model`, `screen`, `entry_id` (an id the app makes for the entry) and `occurred_at`. A batch may carry `sent_at` beside `entries`; when it does, `occurred_at` is corrected for the device's clock by the difference between `sent_at` and the time the server received the batch. The browser agent sends none of these. They have the same names whatever `naming` is set to. The strict preset leaves out `device_model` and `screen`, and keeps the others only in the form of a version, an id or a time. The throttle, the caps, the `collect` and `actions` lists, the field list and the deny lists apply as they do to a page. The deny list sees each value before its length limit cuts it, and a parameter named in `never.query_parameters` is blanked in `screen`, which may hold a route or a deep link.

### Error class and fingerprint

Off by default. With `client.classify_errors` on, each `client.error` entry gains:

- `error_class`: `noise` (a bare "Script error.", ResizeObserver loop messages, an error whose top frame is a browser extension's), `chunk_load` (a lazy-loaded part of the app failed to load), `network` (a request failed, was aborted or timed out), `third_party` (the top frame is on a host that is neither the page's nor in `client.first_party_hosts`), or `app`.
- `fingerprint`: 16 hex characters that stay the same for one error across builds. It is made from the class, the error type and the first frame of the app's own code (its file with content hashes removed, and its function name; line and column are left out). Where the function name is minified or missing, the message, with numbers, quoted text and ids removed, takes its place. A value the deny list refuses is left out of it.

The fingerprint is a hash, so whoever can guess what went into it can check the guess. The message therefore goes in only when the line itself would keep the message: under the `strict` preset, or with a rule that removes it, the fingerprint is made without it, and errors that differ only in their message share one. A type the line would not keep is left out in the same way, and under `strict` so is the address of the page. The file and the function go in whatever the lists say. If `ClientSensor::message()` is given a closure, no list is known to keep the message, so with any field list or deny rule in force it is left out.

The class is worked out before the field list and the deny list run, so it is right even when the page's address, `source` or the stack is then dropped. Both fields have the same names whatever `naming` is set to. This `fingerprint` is separate from the one [`exceptions.fingerprint`](#fingerprint) adds to `error.exception`, which is made from the PHP exception class, file and function: the two are not comparable, so group by line name as well as fingerprint.

Together they make "a new error of the app's own" and "one error hit from many pages" things a monitor can count.

### Source maps

Off by default. With `client.source_maps` set, each frame of an error's stack that is in one of your own scripts is mapped back to the original file, line, column and function, using a source map on the server's own disk. This happens before the error is classified, so `error_class` and `fingerprint` are made from the original file and function and hold when a build changes file names, lines and minified names.

Keep the maps beside the release they were built with, so each deploy carries its own, and outside the public directory. The build should not publish them, nor leave a `sourceMappingURL` comment pointing at a public address (many build tools call this a hidden source map).

For a build that writes its maps to one directory, name the directory, absolute or relative to `base_path()`:

```php
'client' => [
    'source_maps' => 'storage/source-maps',
],
```

The path of the script's address, without its host, query or fragment, is looked for under that directory with `.map` added: first in full, then with each leading segment removed in turn. For `https://app.example.com/build/assets/app-Ab12.js` that is `build/assets/app-Ab12.js.map`, `assets/app-Ab12.js.map` and `app-Ab12.js.map`, and the first that exists is used. Nothing outside the directory is read, through `..` or a symbolic link.

For any other layout, name a class of your own:

```php
use DevtimeLtd\LaravelObservabilityLog\Contracts\SourceMapResolver;

class ReleaseSourceMaps implements SourceMapResolver
{
    public function resolve(string $script, ?string $release): ?string
    {
        $name = basename((string) parse_url($script, PHP_URL_PATH));

        return $release === null ? null : "/srv/maps/{$release}/{$name}.map";
    }
}
```

```php
'source_maps' => App\Support\ReleaseSourceMaps::class,
```

It is given the script's address as the browser reported it and the `release` the entry was sent with, if it has one, and returns the absolute path of a map on local disk, or `null`. Both arguments come from the browser and may hold anything: `$release` is passed only when it is letters, digits, dots, hyphens, underscores and plus signs, starting with a letter or digit and at most 64 long, but the address is not checked. A path that is not a readable regular file counts as not found.

A map is parsed once, into a lookup file under `storage/framework/cache/observability-log/source-maps`, and read from there afterwards. Build the lookups in a deploy step, so no request has to:

```bash
php artisan observability-log:source-maps
php artisan observability-log:source-maps storage/source-maps   # with a resolver class
```

Run it after the maps are in their final place, where they will be read: a map that is copied or moved counts as a new one, while a change of its owner or permissions makes no difference. A map replaced in place by another with the same size and modification time is not noticed. The command also removes the lookups that neither it nor a request has used for 30 days.

- Every `client.error` entry says in `source_mapped` whether any frame was mapped. A frame that could not be is left exactly as it arrived, and nothing that goes wrong here fails the request.
- The function name is the original one when the frame below is mapped too and names it. A minified name that cannot be translated is left out, and one that does not look minified is kept.
- `source`, `line` and `col` keep the position in the built file.
- A relative source path is kept whole once its leading `./` and `../` are gone, as they only say where the map was: the `../../resources/js/pages/club/Show.tsx` of a standard Vite build is written `resources/js/pages/club/Show.tsx`. A `webpack://` or `webpack-internal://` address is relative too, once its namespace is gone. An absolute path (a leading slash, a `file://` address, a drive letter, a leading `@fs/`) names a place on the machine that built it, so it is cut to its last `node_modules` and what follows, or else to its directory and file name: `/Users/jane/app/src/a.ts` is written `src/a.ts`. The folder right under `Users` or `home` is an account name and is never kept, so `/Users/jane/a.ts` is written `a.ts`. A relative path whose first folder is one that machines use (`Users`, `home`, `root`, `var`, `private`, `tmp`, `opt`, `mnt`, `srv`, `usr`, `workspace`, `builds`, `github` or `runner`, in any case) counts as absolute. A path is percent-decoded once first. Schemes and hosts are always removed.
- **An application whose build writes absolute paths should set `source_map_roots`** to the folder it is built in, such as `['/home/ci/app']`, to keep full paths and stable fingerprints. A root is taken off the front of a path, also of one that climbs to it (`../../../home/ci/app/src/a.ts`), and the rest is kept whole. The fingerprint is made from the path as it is written, so builds in different folders then give the same one. A path that climbs out to a folder not in that list, such as `../../jane/app/src/a.ts`, cannot be told from one of yours and is kept as `jane/app/src/a.ts` unless a root covers it.
- The field list, the deny lists and the strict preset apply to mapped paths as to the addresses they replace. The source code in a map is never logged or stored.
- A map over `source_map_max_bytes`, or one that needs more memory than PHP has left, is not read, and does not count as built. The first `source_map_max_frames` of your own frames are mapped.
- One request builds at most `source_map_builds_per_request` lookups, over all the entries it posts, and none that another process is building. Frames left out by that are mapped once the lookup is there. With 0, only the command builds them.
- Only version 3 maps with a flat `mappings` string are read. Indexed maps (with `sections`), maps whose tokens are out of order on a line, inline maps and maps at an address are not supported. The package never fetches a map or reads a `sourceMappingURL`.

### Customising the entry

`ClientSensor::extend/using/message` take the kind as an argument, and see the older field names whatever `naming` is set to. `using()` receives the raw browser payload, so anything it keeps is unvalidated.

```php
ClientSensor::extend(function ($request, string $kind, array $entry) {
    $entry['release'] = config('app.release');

    return $entry;
});

ClientSensor::message(fn (string $kind) => 'browser.'.$kind);
```

## Header capture

Off by default on the request and exception sensors (job entries don't capture headers). Typical payload adds 1 to 3 KB per entry. Enable for the whole package:

```env
OBSERVABILITY_LOG_CAPTURE_HEADERS=true
```

To enable on only one sensor, publish the config and toggle `capture_headers` on that section alone.

When enabled, headers are emitted under a `headers` key with lowercase names:

```json
"headers": {
    "accept": "application/json",
    "x-request-id": "abc-123",
    "authorization": "[redacted]",
    "cookie": "[redacted]"
}
```

### Redaction

Sensitive header values are replaced with the literal string `[redacted]` (the key is kept so queries can still filter on presence). Default redact list:

- `authorization`
- `cookie`
- `set-cookie`
- `proxy-authorization`
- `x-csrf-token`
- `x-xsrf-token`
- `x-api-key`
- `x-auth-token`
- `x-access-token`
- `x-session-token`

Matching is case-insensitive. Extend by editing the top-level `redact_headers` config array:

```php
// config/observability-log.php
'redact_headers' => [
    'authorization',
    'cookie',
    'set-cookie',
    'proxy-authorization',
    'x-csrf-token',
    'x-xsrf-token',
    'x-api-key',
    'x-auth-token',
    'x-access-token',
    'x-session-token',
    'x-internal-signing-key',
],
```

### Header value size cap

Captured header values are truncated at `observability-log.header_value_max_length` bytes (default 8192). Set to `null` or `0` to disable. Multi-value headers have each value capped independently.

### Multi-value headers

Headers with a single value are emitted as a string. Headers with multiple values (e.g. `Accept`) stay as an array.

## Trace ID

Every sensor entry can include a top-level `trace_id` so records from the same lifecycle correlate with a single-field query (for example in Axiom: `where trace_id = 'abc-123'`).

The sensor tries three sources in order:

1. **Configured callable.** Set `observability-log.trace_id` to any callable `fn (?Illuminate\Http\Request $request): ?string` for full control. Use a static-method form so `php artisan config:cache` does not choke on a closure (see the [callables and config:cache callout](#shared-defaults)):
   ```php
   'trace_id' => [App\Support\ResolveTraceId::class, 'resolve'],
   ```
   If you do not cache your config, an inline closure works the same way:
   ```php
   'trace_id' => fn (?Illuminate\Http\Request $request) => $request?->attributes->get('trace_id'),
   ```
2. **Configured header list.** The default is a first-match-wins array (always cache-safe):
   ```php
   'trace_id' => ['X-Request-Id', 'X-Trace-Id', 'X-Correlation-Id'],
   ```
3. **Laravel `Context` facade.** Set a correlation id once from middleware and every sensor picks it up, including queued jobs dispatched from that request (Context propagates across queue serialization):
   ```php
   use Illuminate\Support\Facades\Context;
   use Illuminate\Support\Str;

   Context::add('trace_id', Str::uuid()->toString());
   ```

When nothing resolves, the `trace_id` field is omitted.

With [`trace.mint`](#trace-context) on, the package makes the id itself and this option is not read.

Resolved ids are capped at `observability-log.trace_id_max_length` bytes (default 128). Set to `null` or `0` to disable.

## Global fields via Context

Note these Trace IDs aren't special: anything on Laravel's `Context` is attached to every log record by the built-in `ContextLogProcessor`. A single `Context::add()` call (in middleware, a listener, or `AppServiceProvider::boot()`) surfaces a field on every sensor entry without any per-sensor wiring.

```php
use Illuminate\Support\Facades\Context;

Context::add('release_id', config('app.release_id'));
```

Every `http.request`, `job.attempt`, `console.command`, and `schedule.task` then carries `release_id`. Useful for deploy-line overlays (`min(_time) where release_id = X`), tenant tagging, environment markers, and similar. `Context` propagates through queue serialization, so jobs dispatched from a request keep the same value.

## Trace context

Off by default. With `trace.mint` on, the package makes the ids itself instead of reading one from a header:

```php
'trace' => [
    'mint' => true,
    'accept' => [],                       // ['traceparent'] to continue a trace from outside
    'propagate_to' => ['api.example.com'], // outgoing hosts sent a traceparent header
    'response_header' => 'X-Trace-Id',     // echo the trace id to the client
],
```

- **Ids follow W3C Trace Context.** `trace_id` is 32 lowercase hex characters (a random UUID v4 without hyphens) and `span_id` is 16.
- **A trace starts** with each HTTP request, Artisan command and scheduled task. Queued jobs continue the trace of whatever dispatched them; a job that arrives with no trace starts one.
- **Unit entries** (`http.request`, `console.command`, `schedule.task`, `job.attempt`, `http.outgoing`) carry their own `span_id`, a `parent_span_id` unless they are the root, and `started_at`. A job attempt's parent is the unit that dispatched it; an outgoing call's parent is the unit it was made in.
- **Point entries** (`error.exception`, `job.queued`, `client.*` and your own lines) carry the `trace_id` and `span_id` of the unit they happened in.
- **The trace id is kept in Laravel Context** under `trace_id`, so a hand-written `Log::` line carries it too.
- **An id from outside is ignored.** While `mint` is on, the [`trace_id`](#trace-id) header list is not read. A `traceparent` request header is continued only when `accept` lists it.
- **`traceparent` is sent only to hosts in `propagate_to`** (an exact host, or `*.example.com` for subdomains; a port, when given, must match), and never replaces one the application set itself.
- **Work after the response keeps the request's trace:** terminating callbacks, `afterResponse()` jobs and `defer()` still carry it. The next request, job, command or task in the same process starts clean.

`ObservabilityLog::traceId()` returns the current trace id, for showing a reference on an error page.

An application that puts its own `trace_id` into Laravel Context (a middleware that seeds a UUID, say) should remove that when it switches `mint` on. The package owns the key from then on, and an id in any other form written there is not used.

Each scheduled task gets a fresh trace, including `Schedule::call` closures that share one `schedule:run` process.

### Showing the trace id when something fails

Support usually receives a screenshot, which does not show a response header, so put the trace id where the person can see it. Both recipes need `trace.mint` on and `RequestSensor` registered.

For JSON replies, add it to the body in `bootstrap/app.php`:

```php
use DevtimeLtd\LaravelObservabilityLog\ObservabilityLog;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

->withExceptions(function (Exceptions $exceptions) {
    $exceptions->respond(function (Response $response) {
        $traceId = ObservabilityLog::traceId();

        if ($traceId !== null && $response instanceof JsonResponse) {
            $response->setData([...(array) $response->getData(true), 'trace_id' => $traceId]);
        }

        return $response;
    });
})
```

This covers every exception rendered as JSON, validation errors included. Laravel keeps one `respond` callback, so if the application already has one, add this to it. The application's own screens then show `trace_id` beside their error message.

For an error page, add it to the view, for example `resources/views/errors/500.blade.php`:

```blade
@if ($traceId = \DevtimeLtd\LaravelObservabilityLog\ObservabilityLog::traceId())
    <p>Reference: <code>{{ $traceId }}</code></p>
@endif
```

With `app.debug` on, Laravel shows its debug page for an unhandled exception instead of this view.

### Different hosts for the app and its API

When a page calls an API on another origin, the browser applies the API's CORS settings to the trace headers as well. In the API's `config/cors.php`:

```php
'allowed_headers' => ['Content-Type', 'Authorization', 'traceparent'], // for the browser to send it
'exposed_headers' => ['X-Trace-Id'],                                   // for the client to read it
```

- **`allowed_headers`** must include `traceparent` if the client sends one. Laravel's default of `['*']` already allows it; a list that names headers has to name this one too. The API continues the trace only when `trace.accept` lists `traceparent`.
- **`exposed_headers`** must include the name set in `trace.response_header`. Laravel's default is empty, so without this the header arrives but the client's code cannot read it.

The package's own client ingest route needs none of this. The browser script carries the trace id in the body, and posts to the host that served the page unless it is given another; the route then answers with its own headers for the origins in [`client.allowed_origins`](#reporting-to-another-host), `traceparent` among those it allows.

## Field list

Off by default. With `fields.enforce` on, an entry keeps only the fields listed for its message. Everything else is dropped: the sensor's own fields, whatever a hook added, and whatever Laravel's Context appended.

```php
'fields' => [
    'enforce' => true,
    'preset' => 'strict',
    'lines' => [
        'orders.export.finished' => ['export_id', 'row_count'],
    ],
    'always' => [],
    'unlisted' => env('OBSERVABILITY_LOG_FIELDS_UNLISTED', 'drop'),
    'shapes' => [
        'export_id' => '/\Aexport_[0-9a-z]{26}\z/',
    ],
    'never' => [
        'fields' => ['email', 'password'],
        'values' => ['/[^@\s]+@[^@\s]+\.[a-z]{2,}/i'],
    ],
],
```

- **`preset`** supplies the lists for the package's own entries.
  - `standard` is what the sensors emit by default, without URLs and paths, headers, route parameters, exception context and trace arguments. It keeps the route name and pattern. Add a URL back for one line with `'add' => ['http.request' => ['url.full', 'url.path']]`, which works for a browser line such as `client.error` too.
  - `strict` is for applications where a log line must not point at a person or carry free text: no user id, IP, user agent, referrer, URL, path, query string, redirect target, exception message or slow query SQL. It keeps the route name and pattern, status, timings, counters, the exception class, file, line and stack. A `client.error` line loses its message and its `source`, and its stack is rewritten to the frames alone: the message is removed, and each frame keeps its function name and the name of its script file with the line and column (`at save (app.js:10:5)`), with no host, directory or query string. A frame whose address does not end in a script file, such as one from a script written into the page itself, has `inline` in place of the name. A frame in a form the package does not know is left out. The error's type is kept only when it looks like a class name, `viewport` only when it is a size (`390x844`), `page_id`, `update_id` and `entry_id` only when they are at most 64 letters, digits, hyphens and underscores, `app_version`, `app_build` and `os_version` only when they look like a version or a commit hash, and `trace_id` only when it is at most 128 of the same characters, as a page can send anything in them. With [`trace.mint`](#trace-context) on, `trace_id` has to be 32 lowercase hex characters and not all zeros.
- **`lines`** lists the fields for your own messages, and replaces the preset's list for a message it names. A nested field is written with a dot (`previous.class`). An integer key is an index and is left out of the path, in every rule and whether or not the array is a list: `clubs.id` reaches `['clubs' => [3 => ['id' => ...]]]`. PHP turns a numeric string key such as `'3'` into an integer, so it counts as one too.
- **`add`** names extra fields for a message on top of whatever list it already has, so a field a hook adds to `http.request` can be kept without restating the preset's list.
- **A key in `lines` or `add` may be a pattern** with `*`, for a hand-written message that carries a value (`'Payment refused: *'`). An exact key wins over a pattern, and the longest matching pattern wins over a shorter one.
- **A message with no list** keeps only the fields allowed on every entry: the trace, identity and service fields, `alert`, and whatever `always` adds.
- **`shapes`** gives a field a pattern its value must match; a value that does not is treated as unlisted. A number or a boolean is checked as its text, `true` as `1` and `false` as an empty string. It applies whether or not `enforce` is on. An exception object is held to the shapes of its parts: `exception.message`, `exception.type` and `exception.stacktrace`, or their older names.
- **`never`** is a deny list on top, also applied whether or not `enforce` is on: field names that must not appear at any depth, and patterns no string value or array key may match.
- **`unlisted`** is `drop`, or `throw` to fail a test. Set `OBSERVABILITY_LOG_FIELDS_UNLISTED=throw` in `phpunit.xml` and a stray field throws `UnlistedField` (or `ForbiddenField` for a `never` hit) from the code that wrote the line. Fields the package itself emits but the preset leaves out are dropped quietly in both modes.

### Deny lists

`never` works with or without `enforce`, so an application that does not use the field list can still keep things out of its lines:

```php
'never' => [
    'use' => [
        \DevtimeLtd\LaravelObservabilityLog\Deny\CommonSecrets::class,
    ],
    'fields' => ['email'],
    'values' => [],
    'values_except' => ['exception.message'],
    'query_parameters' => ['invite'],
    'lines' => [
        'http.request' => ['url.query'],
        'job.*' => ['connection'],
    ],
],
```

- **`fields`** and **`values`** apply to every line. An invalid pattern throws `InvalidDenyList` when the application boots, whichever mode `unlisted` is in. A valid one that cannot be run against a particular value counts as a hit for that value. Captured headers, trace ids and browser fields are checked before their byte limits cut them. A field that reads exactly `[redacted]` is not a hit by name, so captured headers such as `cookie` stay as they are. Names ignore case and read `-` as `_`, so `api_key` also covers `API-Key`. A name covers everything beneath it, whether written nested or with dots: `member` drops `['member' => ['name' => ...]]` and `member.name`. A name with dots matches at any depth and in both forms too, so `member.name` also drops the name from `['order' => ['member' => ['name' => ...]]]`. Patterns are checked against array keys too. Unless `naming` is `legacy`, `exception` covers every field an exception is flattened into, on `error.exception` and `client.error` lines as well. A name with an OpenTelemetry form and an older one is one of two sorts, [set out below](#which-names-cover-each-other).
- **`values_except`** names fields the `values` patterns do not apply to, such as a message that may contain an email address. It covers everything beneath the field, and matches names as `fields` does, at any depth and [in either naming](#which-names-cover-each-other). The other rules still apply to those fields. It is set in the config only, not by a class in `use`. An entry reaches further than its name suggests: `exception.message` also exempts every field called `message`, at any depth on any line, and `path` also exempts `code.file.path`. The narrower the entry, the better.
- **`lines`** drops fields from one kind of line only. The key is the line's name (`http.request`, `job.attempt`, or one of your own) and may use `*`. Every key that matches applies. Field names match as they do in `fields`, under either naming.
- **`query_parameters`** keeps the parameter and replaces its value with `[redacted]`, in the fields `url`, `url.full`, `query_string`, `url.query`, `referer`, `referrer`, `redirect_to`, `from`, `to`, `source` and `screen`, and in addresses quoted in the text of `message`, `exception.message`, `error_message`, `stack` and `exception.stacktrace`. These are matched by field name at any depth. No other field is read for addresses. Names ignore case, and `token` also covers `token[]` and `user[token]`. Blanking is not a violation, so it never throws.
- **`use`** lists classes that supply `fields`, `values`, `lines` and `query_parameters`, added to your own entries. A class that does not exist or does not implement `Deny\DenyList` throws `InvalidDenyList` when the application boots.

Every setting except `lines` is an array of non-empty strings, whatever its keys, and `lines` maps a line's name to such an array. Anything else, in the config or returned by a class, throws `InvalidDenyList` when the application boots.

While any of these or `shapes` is set and the field list is not enforced on a line, an exception object in its context is written as an array the rules can read: its class, message, code, file and line, a `trace` of `file:line` strings with no arguments, and the `previous` chain in the same form. `exceptions.trace_args_max_frames` and `exceptions.previous_max_depth` cap them. Where the field list is enforced, an exception object is dropped.

`CommonSecrets` covers the usual names for passwords, tokens, keys and cookies, value patterns for bearer tokens, private keys, JSON Web Tokens and well-known key prefixes, and the query parameters that carry them. Names match whole: `token` is dropped and `token_count` is kept. Extend it to add your own:

```php
use DevtimeLtd\LaravelObservabilityLog\Deny\CommonSecrets;

class ClubSecrets extends CommonSecrets
{
    public function fields(): array
    {
        return [...parent::fields(), 'due_date'];
    }

    public function lines(): array
    {
        return ['http.request' => ['url.query']];
    }
}
```

Each class is read once per process. `Deny\DenyRules::flush()` forgets what was read, for a test or a long-running worker.

### Which names cover each other

A rule that removes (`fields.never` and `shapes`), and `fields.never.values_except`, may use the OpenTelemetry name or the older one, whichever `naming` is set.

- **These pairs cover each other on every line and at any depth**, in Context, headers, route parameters, exception context and trace arguments as well: `user.id` and `user_id`, `client.address` and `ip`, `user_agent.original` and `user_agent`, `url.full` and `url`, `url.path` and `path`, `url.query` and `query_string`, `exception.message` and `message`, `http.response.body.size` and `response_size`, `http.route` and `route_pattern`.
- **These are ordinary words that mean something else elsewhere**, so their pairs hold only on the lines that rename the field, at any depth there: `status`, `method`, `scheme`, `host` and `route` on `http.request`, `http.outgoing` and `error.exception` (`http.outgoing` has no `scheme` or `route`), and `class`, `file`, `line`, `code` and `trace` on `error.exception` and inside an exception on any other line. On `client.error`, `exception.message`, `exception.type` and `exception.stacktrace` cover `error_message`, `error_type` and `stack`.
- **To deny one of those words where it is not renamed, name it as it is written:** `status` on `job.attempt`, `console.command` and `schedule.task`, `class` on `job.queued` and `job.attempt`, `host` on browser lines, `line` on `client.error`, and any of them on a line of your own. The `host` of a browser line is the host in the page's address, which identifies a customer where each customer has a subdomain.

`laravel.exception.code`, which 0.8.0 wrote, still means `php.exception.code` in any of these settings and in the lists below.

`shapes` match a field by its path, so a shape for `user.id` checks `user_id` at the top of a line and not one inside another field.

**A list that keeps does not widen in this way.** In `fields.lines`, `fields.add` and `fields.always`, an older name also stands for the OpenTelemetry name on the lines that rename that field, and nowhere else. `message` keeps the message of an `error.exception` line. To keep the exception's message on `job.attempt`, `schedule.task`, `http.outgoing` or `client.error`, list `exception.message`. Under `legacy` a list matches the name as it is written.

### Scope and reach

**`scope`** decides what the list reaches. `channel`, the default, holds every record on the channel to it. `package` leaves a record alone when its message has no list at all, so an application can adopt the list for the package's entries first and bring its hand-written lines in one at a time; `never` and `shapes` still apply to every record.

Under the default scope the list is enforced on the channel, not only on the package's own entries: every record written to a channel the package writes to is held to it, so a hand-written `Log::` call there keeps only its listed fields. To hold another channel to the same list, tap it in `config/logging.php`:

```php
'tap' => [\DevtimeLtd\LaravelObservabilityLog\Support\EnforceFieldList::class],
```

Values are checked as they will be written: dates as RFC 3339 strings, an Eloquent model as its class and key, arrayable and JSON-serialisable objects as arrays, any other object as its class name. An array more than 16 levels down, or one that contains itself, is written as `[nested too deeply]`. While trace ids are minted, a `trace_id` or `span_id` that is not in the W3C form is dropped, and `alert` is kept only when it is `true`.

A handler that cannot take Monolog processors cannot be held to the list; under `unlisted = throw` it raises `UnguardedHandler` so a test reveals it.

Two things the list cannot reach: a record's message text (Laravel's own exception log line uses the exception message, so keep the package's channel separate from the default one when messages must not ship), and anything a formatter adds while writing, such as Laravel Cloud's `cloud_request_id`.

`http.request` entries carry the matched route's URI template (`/users/{user}`) as `http.route`, null for a fallback route. Under the older names the field is `route_pattern`, and it is written only with `enforce` on.

## Identity slots

Off by default. Two optional ids the application supplies, each checked against a pattern:

```php
'identity' => [
    'session_id' => '/\Asession_[0-9a-z]{26}\z/',
    'pseudonym_id' => '/\Apseudonym_[0-9a-z]{26}\z/',
],
```

```php
use DevtimeLtd\LaravelObservabilityLog\ObservabilityLog;

ObservabilityLog::identify(sessionId: $sessionId, pseudonymId: $pseudonymId);
ObservabilityLog::forgetIdentity();
```

The values are kept in Laravel Context, so queued jobs inherit them, and are stamped on every entry as `session_id` and `pseudonym_id`. A value that does not match its pattern is never stored or logged. The package makes neither id: what a session is, and how a pseudonym maps to a person, belong to the application.

`session_id` means one visit or one app launch: a random id the application makes up for the purpose. It is never Laravel's session id, which is a credential that lets whoever holds it act as the visitor. While the slot is on, the package refuses the current Laravel session's id like any other invalid value, whether it is passed to `identify()` or is already on a line. An invalid value found in Context is forgotten when the package writes a line, left out of job payloads, and removed from every line on the channels the package writes to.

What this cannot catch: the check compares a value with the session of the current request. A queue worker or a command has no session to compare with, so there only the pattern applies. The same goes for a request whose session has not started, and for the id a session had before it was regenerated. Laravel's session ids are 40 letters and digits, so give the slot a pattern they cannot match, such as the `session_` prefix above.

## OpenTelemetry names

By default a field that has an [OpenTelemetry semantic convention](https://opentelemetry.io/docs/specs/semconv/) name is written under it. Leave `naming` unset for these default names, or set `OBSERVABILITY_LOG_NAMING=legacy` for the package's older ones:

| Entry | Older name | Default name |
|---|---|---|
| `http.request`, `http.outgoing` | `method`, `status` | `http.request.method`, `http.response.status_code` |
| | `url`, `scheme`, `path`, `query_string` | `url.full`, `url.scheme`, `url.path`, `url.query` |
| | `host`, `response_size` | `server.address`, `http.response.body.size` |
| `http.request` | `route_pattern`, `route` | `http.route`, `laravel.route.name` |
| | `ip`, `user_agent`, `user_id` | `client.address`, `user_agent.original`, `user.id` |
| `error.exception` | `class`, `message`, `trace` (string form) | `exception.type`, `exception.message`, `exception.stacktrace` |
| | `code` | `php.exception.code` (the package's own; OpenTelemetry has no name for it) |
| | `file`, `line` | `code.file.path`, `code.line.number` |
| `client.error`, `client.vital`, `client.action`, `client.pageview` | `url`, `path` | `url.full`, `url.path` |
| | `user_agent`, `ip` | `user_agent.original`, `client.address` |
| `client.error` | `error_message`, `error_type`, `stack` | `exception.message`, `exception.type`, `exception.stacktrace` |
| `job.attempt`, `schedule.task`, `http.outgoing` | nested `exception.class`, `.message`, `.file`, `.line`, `.code` | the same flat names as `error.exception` |

`url.path` is written with its leading slash. Keys are flat strings containing dots, as OpenTelemetry attributes are. Fields with no stable convention name keep their own (`duration_ms`, the job, command and schedule fields, `session_id`, `pseudonym_id`), as does everything else on a browser line. Its `host` is the host in the page's address, so it is not `server.address`. `fields.lines`, `fields.add` and `fields.always` can be written in either naming, except that under `legacy` only the older names match. For `fields.never` and `shapes`, see [which names cover each other](#which-names-cover-each-other).

**Where the package stands against OpenTelemetry.** The package [exports](#export) OpenTelemetry log records using the semantic conventions' names; it is not an OpenTelemetry SDK and emits no spans or metrics. Its trace and span ids follow W3C Trace Context while [`trace.mint`](#trace-context) is on. A channel with any other driver gets the same entries, under the same names, in that driver's own format.

Two of the names it uses, `user.id` and `http.response.body.size`, are marked Development by OpenTelemetry and may change. Every other name it takes from OpenTelemetry was Stable when this release was written.

Under either naming, `service.name`, `service.version` and `deployment.environment.name` are stamped on every entry when set:

```env
OBSERVABILITY_LOG_SERVICE_NAME=shop-api
OBSERVABILITY_LOG_SERVICE_VERSION=3f2a91c
OBSERVABILITY_LOG_SERVICE_ENVIRONMENT=production
```

## Export

The package can export its lines as OpenTelemetry log records. The endpoint must accept OTLP log records over HTTP as JSON. The package builds the requests itself, with no OpenTelemetry SDK, extension or collector involved, and it emits no spans or metrics.

### Setting it up

Add a channel with the `observability-log` driver to `config/logging.php`:

```php
'export' => ['driver' => 'observability-log', 'level' => 'debug'],
```

Then name the endpoint and point the package at the channel:

```env
OBSERVABILITY_LOG_CHANNEL=export
OBSERVABILITY_LOG_EXPORT_ENDPOINT=https://logs.example.com/v1/logs
OBSERVABILITY_LOG_EXPORT_HEADERS=x-example-key=Bearer%20abc123,x-example-source=shop
```

To send beside a channel you already use, list both in `OBSERVABILITY_LOG_CHANNEL`. Hand-written `Log::` lines on the channel are sent as well. Sending needs PHP's curl extension.

Send one line and read the reply:

```bash
php artisan observability-log:export-check export
```

As it stands, lines are sent directly from the process that wrote them. For production, use the [spool](#sending).

### Settings

These live under `export` in `config/observability-log.php`. A key of the same name on the channel wins, so two channels can send to two places.

| Setting | Variable | Default |
|---|---|---|
| `endpoint` | `OBSERVABILITY_LOG_EXPORT_ENDPOINT`, used as written | None |
| `headers` | `OBSERVABILITY_LOG_EXPORT_HEADERS` | None |
| `compression` (`gzip` or `none`) | `OBSERVABILITY_LOG_EXPORT_COMPRESSION` | `gzip` |
| `timeout` (sending from the spool, ms) | `OBSERVABILITY_LOG_EXPORT_TIMEOUT` | 10000 |
| `inline_timeout` (direct sending, ms) | `OBSERVABILITY_LOG_EXPORT_INLINE_TIMEOUT` | 2000 |
| `transport` (`http` or `spool`) | `OBSERVABILITY_LOG_EXPORT_TRANSPORT` | `http` |
| `spool_path` | `OBSERVABILITY_LOG_EXPORT_SPOOL_PATH` | `storage/logs/observability-spool` |
| `spool_max_bytes` | `OBSERVABILITY_LOG_EXPORT_SPOOL_MAX_BYTES` | 67108864 (64 MiB) |
| `spool_file_mode` (octal) | Config only | `0600` |
| `max_records` (lines in one request) | Config only | 1000 |
| `max_request_bytes` (before compression) | Config only | 4194304 (4 MiB) |
| `resource_attributes` (name to value) | Config only | `[]` |

- **The package reads only its own settings**, and none of them switches the export on. Only a channel with the `observability-log` driver does.
- **Headers travel only with the endpoint they were set beside.** `OBSERVABILITY_LOG_EXPORT_HEADERS` is used with the package's own endpoint. A channel with its own `endpoint` sends only its own `headers`. A channel with `headers` of its own must have an `endpoint` of its own as well: if that is missing, or comes from a variable that is not set, the channel cannot be created.
- **The endpoint must begin with `https://` or `http://`.** Plain `http://` sends the headers unencrypted, so keep it for a collector on the same machine.
- **There is no localhost default.** Without an endpoint the channel cannot be created.
- **A channel the driver refuses** (no endpoint, one without `https://` or `http://`, or `headers` without an endpoint of its own) falls back to Laravel's emergency logger, which writes that channel's lines to the application's log file. Hand-written lines reach it without the field list; the package's own lines are filtered before they reach any logger. `observability-log:export-check` shows the refusal.
- **An empty variable counts as unset**, and a number set to 0 means the default.
- **Headers in a variable** are `key=value,key=value` with percent-encoded values, so a space is `%20`. In the config they can also be an array, whose values are sent as they are.

### How a line becomes a record

| Part of the record | From |
|---|---|
| `timeUnixNano`, `observedTimeUnixNano` | When the line was written |
| `severityNumber`, `severityText` | The log level: debug 5, info 9, notice 10, warning 13, error 17, critical 18, alert 19, emergency 21 |
| `eventName` | The line's name, when it is lower case and dotted (`http.request`) and at most 256 characters |
| `body` | The line's name or message, always |
| `traceId`, `flags` | `trace_id`, when it is 32 lowercase hex characters and not all zeros. `flags` is then 1 |
| `spanId` | `span_id`, when it is 16 lowercase hex characters, not all zeros, and the trace id was valid |
| Resource | `service.name`, `service.version`, `deployment.environment.name`, `service.instance.id`, and what `resource_attributes` sets |
| Attributes | Everything else, under the name it has on the line, including `parent_span_id`, `started_at`, `duration_ms` and fields from Laravel's Context |

- **An id in any other form stays an attribute**, a UUID with hyphens for example. Turn [`trace.mint`](#trace-context) on to have the ids in their own places.
- **Types are kept.** Strings, integers, decimals and booleans are sent as such, a list as an array and a keyed array as a map. A field that is null is left out. Anything more than 10 levels down is written as `[nested too deeply]`.
- **`user.id` is sent as a string**, the type OpenTelemetry gives it.
- **An exception object** under `exception` on a hand-written line becomes `exception.type`, `exception.message` and `exception.stacktrace`, the stack without arguments.
- **The log channel's name is not sent.**
- **When `naming` is `legacy`** the attributes keep the older names, and the record's OpenTelemetry schema address (`schemaUrl`, version 1.43.0) is left out.

The resource says which service the lines came from. Each value is the first of these that is set:

| Attribute | Sources, in order |
|---|---|
| `service.name` | The line's own field, `OBSERVABILITY_LOG_SERVICE_NAME`, `resource_attributes`, then `unknown_service:php` |
| `service.version` | The line's own field, `OBSERVABILITY_LOG_SERVICE_VERSION`, `resource_attributes` |
| `deployment.environment.name` | The line's own field, `OBSERVABILITY_LOG_SERVICE_ENVIRONMENT`, `resource_attributes` |
| `service.instance.id` | `OBSERVABILITY_LOG_SERVICE_INSTANCE_ID`, `resource_attributes`, then a UUID made from the host name, the same for every process on that host |
| Any other name | `resource_attributes` |

`resource_attributes` maps names to values, such as `'cloud.region' => 'eu-central-1'`, and affects only what is exported. Every value is sent as a string. An array, a null, an empty string or an entry without a name is left out.

An `http.request` line at `info` with these fields:

```json
{
    "http.request.method": "GET",
    "http.route": "/orders/{order}",
    "http.response.status_code": 200,
    "user.id": 42,
    "duration_ms": 4.47,
    "trace_id": "4bf92f3577b34da6a3ce929d0e0e4736",
    "span_id": "05c8d74ddc85697b",
    "service.name": "shop-api"
}
```

is sent as:

```json
{"resourceLogs": [{
  "resource": {"attributes": [
    {"key": "service.name", "value": {"stringValue": "shop-api"}},
    {"key": "service.instance.id", "value": {"stringValue": "8b75369e-af10-5718-b46a-cb8683e12958"}}
  ]},
  "scopeLogs": [{
    "scope": {"name": "devtime-ltd/laravel-observability-log", "version": "v0.9.0"},
    "logRecords": [{
      "timeUnixNano": "1798541386185269000",
      "observedTimeUnixNano": "1798541386185269000",
      "severityNumber": 9,
      "severityText": "INFO",
      "eventName": "http.request",
      "body": {"stringValue": "http.request"},
      "traceId": "4bf92f3577b34da6a3ce929d0e0e4736",
      "spanId": "05c8d74ddc85697b",
      "flags": 1,
      "attributes": [
        {"key": "http.request.method", "value": {"stringValue": "GET"}},
        {"key": "http.route", "value": {"stringValue": "/orders/{order}"}},
        {"key": "http.response.status_code", "value": {"intValue": "200"}},
        {"key": "user.id", "value": {"stringValue": "42"}},
        {"key": "duration_ms", "value": {"doubleValue": 4.47}}
      ]
    }],
    "schemaUrl": "https://opentelemetry.io/schemas/1.43.0"
  }],
  "schemaUrl": "https://opentelemetry.io/schemas/1.43.0"
}]}
```

### Sending

`transport` decides what happens to the lines a process has collected. Either way they are held in memory and handed over when the request, job or command ends, or sooner at `max_records` or `max_request_bytes`. Queue workers hand over after each job, and Octane after each request, task and tick. A long-running command of your own hands over only at those limits and when it ends. A process killed outright loses what it was holding.

**`http`** sends straight from that process.

- It makes one attempt, with `inline_timeout` as its limit. If the endpoint refuses the lines for any reason or cannot be reached, they are dropped, with a warning in PHP's error log.
- It needs nothing else running, which suits development and low volumes.

**`spool`** appends the lines to a file on disk, and `observability-log:export-daemon` sends them. Use it in production:

```env
OBSERVABILITY_LOG_EXPORT_TRANSPORT=spool
```

What the daemon does depends on the reply:

| Reply | Lines from the spool |
|---|---|
| 2xx | Sent. Lines the reply says were rejected are not sent again, and are counted in a warning |
| 408, 429, 430, 500, 502, 503, 504, or no reply | Kept and tried again |
| 401, 403 | Kept and tried again after five minutes, so a wrong or expired token does not cost any lines while the spool has room |
| Anything else, such as 400, 404, 413 or a redirect | That request's lines are dropped with a warning, and the rest carry on |

- **`Retry-After`** is followed on the statuses in the second row, in seconds or as a date, up to five minutes.
- **Without it, the wait doubles** with each failure, from the daemon's interval up to five minutes, with some randomness. A request that is accepted resets it.
- **Each channel waits on its own**, so one endpoint that is down does not hold up another.
- **A line can arrive twice**, when the endpoint accepted a request and its reply was lost.

Under either transport, a single line larger than `max_request_bytes` is dropped with a warning.

### Commands

| Command | What it does |
|---|---|
| `observability-log:export-daemon {channel?} {--interval=5}` | Keeps sending what is in the spool, pausing `interval` seconds between passes (at least 1) |
| `observability-log:export {channel?}` | Makes one pass over the spool and ends, for running from the scheduler instead of a daemon |
| `observability-log:export-check {channel?}` | Sends one line named `observability.check` straight to the endpoint, past the spool, and prints the reply without the credentials in the headers or the endpoint |

Without a channel, each covers every export channel that uses the spool. `observability-log:export-check` also takes the name of a channel that sends directly.

Exit codes:

- **All three** exit 1 when a channel cannot be used: it does not use the `observability-log` driver, has no endpoint or one without `https://` or `http://`, has `headers` but no `endpoint` of its own, or has an unknown transport. Without a channel argument, one such export channel stops the command for all of them.
- **`observability-log:export-check`** exits 0 only when every line it sent was accepted with a 2xx reply that is empty or a JSON object, and 1 otherwise. A web page from a proxy or a sign-in wall is reported as not a JSON object. It also exits 1 when no channel uses the spool and none was named.
- **`observability-log:export`** exits 0 once its pass is over, even if lines were kept or refused. Read its output for those.
- **`observability-log:export-daemon`** exits 0 when it is stopped, and 1 straight away when no channel uses the spool.

### Running the spool

- **Keep the daemon running** under a process supervisor on every server that writes lines, as a user that can read and write the spool directory.
- **Writers and the sender must run as the same user** by default. The package creates the spool directory with mode 0700 and its files with 0600, so other users on the server cannot read the lines. If your web server, workers and daemon run as different users in one group, set `export.spool_file_mode` to `0660`, which makes the directory 0770. The mode is applied only when a file or directory is created, so change those that already exist yourself.
- **Restart it on each deploy.** It reads its settings once, when it starts.
- **Install PHP's pcntl extension** for a clean stop. On SIGTERM or SIGINT the daemon finishes the request in flight and exits, so give the supervisor longer than `timeout` before it kills the process. Without pcntl it stops at once, and the request in flight may be sent again.
- **Each channel has one spool file**, named after the channel, so the channel must be listed in `config/logging.php`. One built on the fly with `Log::build()` cannot use the spool. Two channels with identical settings share a file.
- **Two applications must not share a `spool_path`** if they have a channel of the same name, or each would send the other's lines.
- **`spool_max_bytes` limits two things.** The file being written stops taking new lines when it is full, which happens when no daemon is running. The files waiting to be sent are held to the same limit by dropping the oldest, which happens when the endpoint has been unreachable for a long time. Both leave a warning, and together they can use twice the limit on disk.
- **Empty the spool before renaming a channel or switching it back to `http`.** Files under the old name, or for a channel that no longer uses the spool, are never sent. Check that none named after the channel are left in the spool directory.
- **Add `observability-log:export` to `commands.ignore`** if you schedule it, unless you want a `console.command` entry for each run.

### What is kept out

- **The [field list](#field-list) and deny lists are applied to each line before it is sent** or written to the spool, on every export channel, with no tap needed.
- **The resource goes through the deny lists and `shapes` too**, so a denied `service.version` is not put back by `resource_attributes`. A denied name is absent from the resource.
- **A record's message text is not filtered**, and it is sent as the `body`. If your application's default log channel is also the export channel, Laravel's own line for an exception carries the exception's message there, even under the `strict` preset. To avoid it, keep the export channel out of the default stack and write only the package's lines to it.
- **Headers are never written to the spool.**
- **A header value, query string value or password that a server repeats in its reply** is replaced with `[redacted]` in warnings and in what `observability-log:export-check` prints, when it is at least four characters long.
- **Warnings about sending go to PHP's error log**, never through a Laravel log channel, so a failing export cannot feed itself. Most are given once per process. The daemon also prints when lines are kept and when it will try again.

### Limits

- **JSON only.** An endpoint that takes only protobuf needs something in front of it that converts.
- **A queued job on the `sync` driver sends inside the web request** under the `http` transport, so a slow endpoint holds up the visitor for up to `inline_timeout`.
- **Where a store files each part of a record is up to the store.** Send a few lines and look at the field names it gives them before building dashboards or monitors on it.

## Your own lines and alerts

`ObservabilityLog::emit()` writes an entry of your own through the same pipeline as the sensors, on the top-level channel: trace and identity ids, service fields, naming and the field list all apply.

```php
ObservabilityLog::emit('orders.export.finished', ['export_id' => $id, 'row_count' => $rows]);
ObservabilityLog::emit('orders.export.slow', ['export_id' => $id], 'warning');
```

An alert is an entry with a registered name, written at its own level and marked `alert: true`, so a monitor can match on the name or the mark instead of free text:

```php
'alerts' => [
    'level' => 'error',
    'names' => [
        'payments.webhook.rejected' => ['provider', 'count'],
    ],
],
```

```php
ObservabilityLog::alert('payments.webhook.rejected', ['provider' => 'stripe', 'count' => 3]);
```

Fields outside a name's list are dropped, whether or not the field list is enforced. An unregistered name is still written, with no fields, because losing an alert is worse than a bare one. Under `unlisted = throw` both cases throw instead, so a test catches them.

Neither call throws into the application in production. `php artisan observability-log:test-alert` writes the built-in `alert.test`, for proving the path from the application to whoever is notified.

## Testing your application's lines

`ObservabilityLog::fake()` swaps the log channel for a recorder, so your own tests can assert on what the package would have written:

```php
use DevtimeLtd\LaravelObservabilityLog\ObservabilityLog;

ObservabilityLog::fake();

$this->post('/exports')->assertCreated();

ObservabilityLog::assertLogged('orders.export.finished', fn (array $entry) => $entry['row_count'] === 3);
ObservabilityLog::assertNotAlerted('payments.webhook.rejected');
```

| Method | Passes when |
|---|---|
| `assertLogged($line, $where = null)` | the line was written |
| `assertNotLogged($line, $where = null)` | it was not |
| `assertNothingLogged()` | no line was written at all |
| `assertLoggedTimes($line, $times)` | the line was written exactly that many times |
| `assertAlerted($name, $where = null)` | the name was written and marked `alert: true` |
| `assertNotAlerted($name)` | no such alert was written |
| `logged($line = null)` | returns the captured entries, for one line or for all of them in order |

The optional callable receives the entry array and returns whether it matches. `fake()` also returns the recorder, which has the same methods.

Lines from every sensor are captured along with your own, each as it stands after the trace and identity ids, field names, field list and deny list have been applied. Under `unlisted = throw` a violation still throws, including one caused by a field in Laravel's Context. Context fields themselves are not part of the captured entry, because a log channel adds them beside it.

No channel needs to be configured: the fake switches the top-level one on for the test. A sensor whose own `channel` is `null` stays off, and so does the client sensor unless it has a channel. Call `fake()` before the code under test, and after any change the test makes to the package's `channel` settings.

The recorder and the settings it changes live on the application instance. Laravel's base test case builds a new application for every test, so nothing carries over and there is nothing to undo. Calling `fake()` again within a test starts with an empty recorder.

## Heartbeat

```php
Schedule::command('observability-log:heartbeat --queue')->everyMinute();
```

Each run writes `scheduler.heartbeat`. With `--queue` it also dispatches a small job that writes `queue.heartbeat` with `wait_ms`, the time the job waited. A monitor that alerts when no heartbeat has arrived for a few minutes notices a stopped scheduler, a stopped worker, or entries no longer reaching the store. Add `observability-log:heartbeat` to `commands.ignore` unless you also want a `console.command` entry each minute.

## Octane, RoadRunner, Swoole

Tested with repeated-request scenarios in `tests/IntegrationTest.php`. No extra setup required:

- Static callbacks set in `AppServiceProvider::boot()` persist across requests.
- A single shared `DB::listen` registers once per worker in the service provider and dispatches to whichever sensor is currently active.
- `JobSensor` snapshots query counters and `memory_get_peak_usage()` per attempt and emits the delta, so long-lived workers report attempt-specific values rather than process-cumulative ones.
- User callbacks (`using` / `extend` / `message`) run inside `try/catch`; a throw falls back to the default entry and surfaces via `Log::error()`.
- Exception re-entrance is guarded so a logger failure cannot trigger Laravel to re-report.

## Roadmap

Each row shows the entry name emitted on the configured log channel.

- [x] `RequestSensor` (`http.request`), incoming HTTP requests
- [x] `ExceptionSensor` (`error.exception`), exceptions reported via Laravel's exception handler
- [x] `JobSensor` (`job.attempt`, `job.queued`), queued job attempts and enqueues
- [x] `CommandSensor` (`console.command`), Artisan command completions
- [x] `ScheduledTaskSensor` (`schedule.task`), scheduled task completions
- [x] `OutgoingHttpSensor` (`http.outgoing`), outgoing HTTP via the `Http` facade
- [x] `ClientSensor` (`client.error`, `client.vital`, `client.action`, `client.pageview`), browser telemetry
- [ ] `CacheSensor` (`cache.hit`, `cache.miss`, `cache.write`, `cache.delete`), cache operations
- [ ] `MailSensor` (`mail.sent`), mail delivery
- [ ] `NotificationSensor` (`notification.sent`), notification delivery

## Testing

```bash
composer test
```

The browser agent has its own suite:

```bash
cd js && npm ci && npm test
```

## Credits

Sensor class layout inspired by [Laravel Nightwatch](https://github.com/laravel/nightwatch) (MIT).

## License

MIT

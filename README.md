# Laravel Observability Log

A set of sensors that emit structured entries through Laravel log channels. Whatever log driver you use (stack, Axiom, Better Stack, Papertrail, stderr) doubles as your observability pipeline.

Ships seven sensors today (`RequestSensor`, `ExceptionSensor`, `JobSensor`, `CommandSensor`, `ScheduledTaskSensor`, `OutgoingHttpSensor`, `ClientSensor`), with more on the [roadmap](#roadmap).

On top of the sensors, each off until switched on: [trace context](#trace-context) made by the package, a [field list](#field-list) that pins what an entry may carry, [OpenTelemetry names](#opentelemetry-names), and [your own lines and alerts](#your-own-lines-and-alerts) through the same pipeline. The conventions behind them are written down in [docs/convention.md](docs/convention.md).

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

| Field                | Description                                                          |
| -------------------- | -------------------------------------------------------------------- |
| `method`             | HTTP method                                                          |
| `url`                | Full URL                                                             |
| `scheme`             | `http` or `https`                                                    |
| `host`               | Host header value                                                    |
| `path`               | Request path                                                         |
| `query_string`       | Raw query string without the leading `?`, omitted when empty         |
| `route`              | Named route (if any)                                                 |
| `route_params`       | Route parameters (raw values, pre-binding)                           |
| `action`             | Controller action or closure marker, omitted when unavailable        |
| `status`             | Response status code                                                 |
| `content_type`       | Response Content-Type                                                |
| `response_size`      | Response body size in bytes                                          |
| `redirect_to`        | `Location` header on redirect responses (see [Redirect target](#redirect-target)) |
| `user_id`            | Authenticated user ID (null if guest)                                |
| `ip`                 | Client IP (resolution and masking, see [below](#ip-resolution-and-obfuscation)) |
| `user_agent`         | User-Agent header value                                              |
| `referer`            | Referer header value                                                 |
| `duration_ms`        | Total request time in milliseconds                                   |
| `memory_peak_mb`     | Peak memory usage                                                    |
| `db_query_count`     | Number of database queries                                           |
| `db_query_total_ms`  | Total time spent in database queries                                 |
| `db_slow_queries`    | Queries exceeding the slow query threshold                           |
| `headers`            | Full header map when capture is enabled (see [Header capture](#header-capture)) |
| `trace_id`           | Correlation id when resolvable (see [Trace ID](#trace-id))           |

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

`obfuscate_ip` is fail-closed: a `null`/non-string return or a throw collapses the logged `ip` field to `null` rather than the unmasked value. The reasoning is that a misconfigured obfuscator should not silently leak the IP it was meant to hide. If you want the raw IP, leave `obfuscate_ip` unset.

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

> **PII note:** `message` and each entry in `previous[]` is logged verbatim. Some exceptions embed user data (e.g. `PDOException` on a `UNIQUE` constraint may contain `Duplicate entry 'alice@example.com' for key 'users_email'`). Strip or hash via `ExceptionSensor::extend()` if needed.

### Logged fields

| Field       | Description                                                      |
| ----------- | ---------------------------------------------------------------- |
| `class`     | Fully-qualified exception class                                  |
| `message`   | Exception message                                                |
| `file`      | File where the exception was thrown                              |
| `line`      | Line number in that file                                         |
| `code`      | Exception code                                                   |
| `trace`     | Stack trace (see [Trace format](#trace-format))                  |
| `previous`  | Up to 3 previous exceptions as `[class, message]`, when present  |
| `method`    | HTTP method, when a request is bound                             |
| `url`       | Full URL, when a request is bound                                |
| `route`     | Named route, when a request is bound                             |
| `user_id`   | Authenticated user ID, when a request is bound                   |
| `ip`        | Client IP, when a request is bound                               |
| `command`   | CLI command name, when running in console                        |
| `headers`   | Full header map when header capture is enabled                   |
| `trace_id`  | Correlation id when resolvable                                   |

### Trace format

By default `trace` is a multi-line string in the form of `getTraceAsString()`, built without arguments: every frame present, never an argument value, whatever `zend.exception_ignore_args` is set to.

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

A failed query's exception message holds the bound values, so a name or an email address being saved reaches `message`. Laravel 12 always does this; Laravel 13 does unless the connection sets `mask_bindings_in_exception_messages`, where the installed release has that option. Set `exceptions.mask_query_bindings` to write the message with the placeholders left in:

```text
SQLSTATE[HY000]: ... (Connection: mysql, ..., SQL: insert into members (name, email) values (?, ?))
```

It is always on while `fields.enforce` is on. The same setting covers `exception.message` on `job.attempt` and `schedule.task`, for a query that fails inside a job or a scheduled task. It covers exceptions in `previous`, and an exception that repeats the query's message, as Laravel's deadlock and view exceptions do.

It cannot remove everything:

- The database driver's own message is kept, and can quote a value (`Duplicate entry 'alice@example.com' for key 'users_email'`).
- A value written into the SQL itself, instead of bound, stays.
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
| `exception`         | `{class, message, file, line, code}` when the attempt failed           |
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
| `exception`         | `{class, message, file, line, code}` when the task failed                    |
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

| Field           | Description                                                                  |
| --------------- | ---------------------------------------------------------------------------- |
| `method`        | HTTP method                                                                  |
| `url`           | Request URL (query string stripped by default, see [Query string](#query-string)) |
| `host`          | Host portion of the URL                                                      |
| `path`          | Path portion of the URL                                                      |
| `query_string`  | Raw query string when `capture_query_string` is on, omitted otherwise        |
| `status`        | Response status code (omitted on connection failure)                         |
| `response_size` | Response body size in bytes (omitted on connection failure)                  |
| `duration_ms`   | Total request time in milliseconds                                           |
| `exception`     | `{class, message, file, line, code}` when the connection failed              |
| `headers`       | Full header map when `capture_headers` is enabled (redaction applies)        |
| `trace_id`      | Correlation id when resolvable                                               |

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

By default `url` is emitted without its query string and the `query_string` field is omitted entirely. Outgoing query strings frequently embed API keys, OAuth params, or signed-URL secrets you may not want in your log pipeline, so stripping is the safer default. Flip `capture_query_string` to `true` to emit the full URL and surface the raw query as a separate field:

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

`ClientSensor` collects from the browser: unhandled JS errors, Core Web Vitals, named custom events, and client-side pageviews for SPAs. Entries carry the trace ID of the request that rendered the page, so a browser error joins to its `http.request` entry, beside that request's own `duration_ms` and `db_query_count`.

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

The directive inlines a ~1.5 KB (gzipped) script and the config it needs. It exposes `window.observability` (`track`, `pageview`, `flush`, `captureError`) so a page with no build step can send entries:

```html
<button onclick="observability.track('copy', { field: 'countryCode' })">Copy</button>
```
 It renders nothing while the sensor is off, so it is safe to leave in a shared layout. Pass a CSP nonce or override the trace ID with an array: `@observabilityClient(['nonce' => $nonce])`.

### Logged fields

Four messages, each fixed rather than built from anything the browser sent.

| Message | Fields on top of the shared set |
| --- | --- |
| `client.error` | `error_message`, `error_type`, `source`, `line`, `col`, `stack`, `handled` |
| `client.vital` | `vital` (`LCP`, `CLS`, `INP`, `TTFB`, `FCP`), `value`, `rating` |
| `client.event` | `event`, `props` |
| `client.pageview` | `from`, `to`, `nav_type` (`load` or `spa`) |

Every entry also carries `kind`, `page_id`, `trace_id`, `url`, `host`, `path`, `referrer`, `viewport`, `user_agent` and `ip`. The IP resolves and masks through the same `resolve_ip` / `obfuscate_ip` config as every other sensor.

Errors log at `failed_level`; the rest at `level`.

### Custom events

Event names are allowlisted, so a stranger cannot write arbitrary strings into your log stream:

```php
'client' => [
    'events' => ['copy', 'tab', 'field'],
],
```

An empty list accepts none, which is the default.

### Pageviews

Off by default: on a server-rendered site every page view already logs an `http.request`. Turn them on for an SPA, where client-side routing never reaches the server:

```php
'client' => [
    'collect' => ['error', 'vital', 'event', 'pageview'],
],
```

The agent emits the first pageview itself on `init()`, then one per `pageview()` call from your router. A Blade app that never turns the kind on cannot double-count what `http.request` already records.

### Options

| Key | Default | Notes |
| --- | --- | --- |
| `channel` | `env('OBSERVABILITY_LOG_CLIENT_CHANNEL')` | On/off switch. Does not inherit the top-level channel. |
| `path` | `_observability` | Where the browser POSTs. Registered outside the `web` group: `sendBeacon` cannot set headers, so there is no session or CSRF. |
| `middleware` | `['throttle:60,1']` | Applied to that route. |
| `collect` | `['error', 'vital', 'event']` | Kinds accepted. |
| `events` | `[]` | Allowlist for custom event names. |
| `sample_rate` | `1.0` | Fraction of vitals and pageviews the browser sends. Applied client-side, so a sampled-out entry costs no request. |
| `max_body_bytes` | `8192` | Bodies over this are dropped before they are decoded. |
| `max_entries` | `20` | Batches over this are truncated. |
| `stack_max_bytes` | `4096` | Cap on a reported stack. |
| `max_props` | `10` | Cap on event props. |
| `prop_max_length` | `200` | Cap on each prop's string value. |

Whatever it decides, the endpoint answers `204` with no body, so it cannot be used to probe what an app collects.

### Browser package

For apps with a build step, the same agent ships on npm:

```bash
npm install @devtime-ltd/observability-client
```

```js
import { init, track } from "@devtime-ltd/observability-client";

init({ endpoint: "/_observability", collect: ["error", "vital", "event"], trace_id: traceId });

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

### Customising the entry

`ClientSensor::extend/using/message` take the kind as their second argument. `using()` receives the raw browser payload, so anything it keeps is unvalidated.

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

The package's own client ingest route needs none of this: the browser script that `@observabilityClient` renders posts to the host that served the page, and carries the trace id in the body.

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
  - `standard` is what the sensors emit by default, without URLs and paths, headers, route parameters, exception context and trace arguments. It keeps the route name and pattern. Add a URL back for one line with `'add' => ['http.request' => ['url', 'path']]`.
  - `strict` is for applications where a log line must not point at a person or carry free text: no user id, IP, user agent, referrer, URL, path, query string, redirect target, exception message or slow query SQL. It keeps the route name and pattern, status, timings, counters, the exception class, file, line and stack.
- **`lines`** lists the fields for your own messages, and replaces the preset's list for a message it names. A nested field is written with a dot (`exception.class`). An integer key is an index and is left out of the path, in every rule and whether or not the array is a list: `clubs.id` reaches `['clubs' => [3 => ['id' => ...]]]`. PHP turns a numeric string key such as `'3'` into an integer, so it counts as one too.
- **`add`** names extra fields for a message on top of whatever list it already has, so a field a hook adds to `http.request` can be kept without restating the preset's list.
- **A key in `lines` or `add` may be a pattern** with `*`, for a hand-written message that carries a value (`'Payment refused: *'`). An exact key wins over a pattern, and the longest matching pattern wins over a shorter one.
- **A message with no list** keeps only the fields allowed on every entry: the trace, identity and service fields, `alert`, and whatever `always` adds.
- **`shapes`** gives a field a pattern its value must match; a value that does not is treated as unlisted. It applies whether or not `enforce` is on.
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
    'query_parameters' => ['invite'],
    'lines' => [
        'http.request' => ['query_string'],
        'job.*' => ['connection'],
    ],
],
```

- **`fields`** and **`values`** apply to every line. An invalid pattern throws `InvalidDenyList` when the application boots, whichever mode `unlisted` is in. A valid one that cannot be run against a particular value counts as a hit for that value. Captured headers, trace ids and browser fields are checked before their byte limits cut them. A field that reads exactly `[redacted]` is not a hit by name, so captured headers such as `cookie` stay as they are. Names ignore case and read `-` as `_`, so `api_key` also covers `API-Key`. A name covers everything beneath it, whether written nested or with dots: `member` drops `['member' => ['name' => ...]]` and `member.name`. Patterns are checked against array keys too. Under `naming = otel`, `exception` covers every field an exception is flattened into, on `error.exception` lines as well.
- **`lines`** drops fields from one kind of line only. The key is the line's name (`http.request`, `job.attempt`, or one of your own) and may use `*`. Every key that matches applies. Field names match as they do in `fields`, under either naming.
- **`query_parameters`** keeps the parameter and replaces its value with `[redacted]`, in the fields `url`, `url.full`, `query_string`, `url.query`, `referer`, `referrer`, `redirect_to`, `from`, `to` and `source`, and in addresses quoted in the text of `message`, `exception.message`, `error_message` and `stack`. These are matched by field name at any depth. No other field is read for addresses. Names ignore case, and `token` also covers `token[]` and `user[token]`. Blanking is not a violation, so it never throws.
- **`use`** lists classes that supply all four, added to your own entries. A class that does not exist or does not implement `Deny\DenyList` throws `InvalidDenyList` when the application boots.

Every setting except `lines` is an array of non-empty strings, whatever its keys, and `lines` maps a line's name to such an array. Anything else, in the config or returned by a class, throws `InvalidDenyList` when the application boots.

While any of these is set and the field list is not enforced on a line, an exception object in its context is written as an array the rules can read: its class, message, code, file and line, a `trace` of `file:line` strings with no arguments, and the `previous` chain in the same form. `exceptions.trace_args_max_frames` and `exceptions.previous_max_depth` cap them. Where the field list is enforced, an exception object is dropped.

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
        return ['http.request' => ['query_string']];
    }
}
```

Each class is read once per process. `Deny\DenyRules::flush()` forgets what was read, for a test or a long-running worker.

### Scope and reach

**`scope`** decides what the list reaches. `channel`, the default, holds every record on the channel to it. `package` leaves a record alone when its message has no list at all, so an application can adopt the list for the package's entries first and bring its hand-written lines in one at a time; `never` and `shapes` still apply to every record.

Under the default scope the list is enforced on the channel, not only on the package's own entries: every record written to a channel the package writes to is held to it, so a hand-written `Log::` call there keeps only its listed fields. To hold another channel to the same list, tap it in `config/logging.php`:

```php
'tap' => [\DevtimeLtd\LaravelObservabilityLog\Support\EnforceFieldList::class],
```

Values are checked as they will be written: dates as RFC 3339 strings, an Eloquent model as its class and key, arrayable and JSON-serialisable objects as arrays, any other object as its class name. An array more than 16 levels down, or one that contains itself, is written as `[nested too deeply]`. While trace ids are minted, a `trace_id` or `span_id` that is not in the W3C form is dropped, and `alert` is kept only when it is `true`.

A handler that cannot take Monolog processors cannot be held to the list; under `unlisted = throw` it raises `UnguardedHandler` so a test reveals it.

Two things the list cannot reach: a record's message text (Laravel's own exception log line uses the exception message, so keep the package's channel separate from the default one when messages must not ship), and anything a formatter adds while writing, such as Laravel Cloud's `cloud_request_id`.

With `enforce` on or `naming` set to `otel`, `http.request` entries also carry `route_pattern`: the matched route's URI template (`/users/{user}`), null for a fallback route.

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

`naming` is `legacy` by default, which keeps the field names documented above. Set it to `otel` to rename the fields that have an [OpenTelemetry semantic convention](https://opentelemetry.io/docs/specs/semconv/) name:

| Entry | Legacy | `otel` |
|---|---|---|
| `http.request`, `http.outgoing` | `method`, `status` | `http.request.method`, `http.response.status_code` |
| | `url`, `scheme`, `path`, `query_string` | `url.full`, `url.scheme`, `url.path`, `url.query` |
| | `host`, `response_size` | `server.address`, `http.response.body.size` |
| `http.request` | `route_pattern`, `route` | `http.route`, `laravel.route.name` |
| | `ip`, `user_agent`, `user_id` | `client.address`, `user_agent.original`, `user.id` |
| `error.exception` | `class`, `message`, `trace` (string form) | `exception.type`, `exception.message`, `exception.stacktrace` |
| | `code` | `laravel.exception.code` (the package's own; OpenTelemetry has no name for it) |
| | `file`, `line` | `code.file.path`, `code.line.number` |
| `job.attempt`, `schedule.task`, `http.outgoing` | nested `exception.class`, `.message`, `.file`, `.line` | the same flat names as `error.exception` |

`url.path` is written with its leading slash. Keys are flat strings containing dots, as OpenTelemetry attributes are. Fields with no stable convention name keep their own (`duration_ms`, the job, command, schedule and client fields, `session_id`, `pseudonym_id`). Hooks (`using`, `extend`) always see the legacy names; the rename happens after them. Presets and `fields.lines` can be written in either naming.

**Where the package stands against OpenTelemetry.** The aim is to converge on OpenTelemetry's log format, a step at a time. Today the package uses W3C Trace Context for its ids and, under this setting, OpenTelemetry's attribute names. It does not yet write OpenTelemetry's log record or speak OTLP, so an OpenTelemetry backend cannot ingest its entries as they are. OTLP export is the next step.

Under either naming, `service.name`, `service.version` and `deployment.environment.name` are stamped on every entry when set:

```env
OBSERVABILITY_LOG_SERVICE_NAME=shop-api
OBSERVABILITY_LOG_SERVICE_VERSION=3f2a91c
OBSERVABILITY_LOG_SERVICE_ENVIRONMENT=production
```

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

Neither call throws into the application in production. `php artisan observability:test-alert` writes the built-in `alert.test`, for proving the path from the application to whoever is notified.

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
Schedule::command('observability:heartbeat --queue')->everyMinute();
```

Each run writes `scheduler.heartbeat`. With `--queue` it also dispatches a small job that writes `queue.heartbeat` with `wait_ms`, the time the job waited. A monitor that alerts when no heartbeat has arrived for a few minutes notices a stopped scheduler, a stopped worker, or entries no longer reaching the store. Add `observability:heartbeat` to `commands.ignore` unless you also want a `console.command` entry each minute.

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
- [x] `ClientSensor` (`client.error`, `client.vital`, `client.event`, `client.pageview`), browser telemetry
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

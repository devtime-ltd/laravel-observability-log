# Changelog

## [0.10.0] - 2026-12-30

Everything under Added is off until switched on.

### Added

- **Client sensor across hosts** (`client.allowed_origins`). Pages on listed origins can report to the ingest route on another host. The route answers their preflight and never allows credentials, and the agent uses `fetch` without credentials when its endpoint is on another origin. `@observabilityClient(['endpoint' => ...])` points the agent at an absolute address.
- **The agent as a file.** `@observabilityClient(['external' => true])` renders a `<script src>` with the config in a data attribute, for pages whose content security policy forbids inline script.
- **Device fields on client entries:** `platform`, `app_version`, `app_build`, `update_id`, `os_version`, `device_model`, `screen`, `entry_id` and `occurred_at`, the last corrected for the device's clock when the batch carries `sent_at`. They are logged only when sent, under the same names in either naming, so an app can post to the same endpoint. `never.query_parameters` covers `screen`, which may hold a route or a deep link.
- **Error class and fingerprint** (`client.classify_errors`). `client.error` entries gain `error_class` (`app`, `chunk_load`, `network`, `third_party` or `noise`) and a `fingerprint` that holds across builds that change only content hashes and line numbers. They are worked out on the server before the field list and deny lists run, and never from a value the deny lists refuse, nor from a message the line may not carry.
- **Source maps** (`client.source_maps`). The frames of a browser error's stack that are in the application's own scripts are mapped back to the original file, line, column and function before the error is classified, with source maps read from the server's own disk: a directory, or a class that implements `Contracts\SourceMapResolver` for any other layout. `source_mapped` says whether a stack was mapped. `client.source_map_max_bytes`, `client.source_map_max_frames` and `client.source_map_builds_per_request` bound the work. Absolute paths of the machine that built a script are cut short, unless `client.source_map_roots` names the folder it was built in. A map is never fetched over the network.
- **`observability-log:source-maps`** builds the lookups for a directory of maps ahead of time, for a deploy step.

### Changed

- One running page sends at most `client.max_errors` `client.error` entries, 10 by default, and does not send an error identical to the one it has just sent. The agent sent every error before.

## [0.9.0] - 2026-12-29

### Breaking

- **OpenTelemetry names are the default**, written when `naming` is unset. `http.request`, `http.outgoing` and `error.exception` entries, and the exception on `job.attempt` and `schedule.task`, are written under their semantic convention names: `status` is now `http.response.status_code`, `class` is `exception.type`. The browser lines (`client.error`, `client.vital`, `client.action` and `client.pageview`) join them, which they did not under `otel` in 0.8.0: `url` is now `url.full`, `path` is `url.path`, `user_agent` is `user_agent.original` and `ip` is `client.address`. On `client.error`, `error_message` is `exception.message`, `error_type` is `exception.type` and `stack` is `exception.stacktrace`, except that `error_type` keeps its name when it says `UnhandledRejection`, which is no class. The other fields of a browser line keep their names. An exception's code, which `otel` wrote as `laravel.exception.code` in 0.8.0, is now `php.exception.code`: a dashboard or query that reads `laravel.exception.code` needs changing, and config entries in the older spelling still work. A rule written for the parent `laravel.exception` no longer reaches the code and should name `php.exception.code` or `php.exception`. A `fields.never` or `fields.shapes` rule may name a field either way; the Fixed notes say which older names still need their own rule on some lines. A query for `exception.type` or `exception.message` that does not name the line now finds browser errors too. Dashboards, monitors and saved queries that read the older names need changing. To keep the older names, set `OBSERVABILITY_LOG_NAMING=legacy`, or `'naming' => 'legacy'` in the config; what `legacy` writes is unchanged. Any other value, including the `otel` of 0.8.0, now means the default names, as leaving it unset does. A config published from 0.8.0 has `legacy` as the fallback in its own `naming` line and stays on it until that line is changed; one published earlier has no such line and moves to the new names. On `http.request`, `url.path` is written with a leading slash where `path` had none, so a `fields.never.values` or `fields.shapes` pattern anchored on the older form has to be rewritten.
- **`client.event` is now `client.action`**, and its `event` field is `action`. This is the line written when front-end code calls `track()`, whose signature is the same. Its `kind` is `action` too, which is what `ClientSensor` hooks receive. In the config, `client.messages.event` is `client.messages.action`, `client.events` is `client.actions`, and `event` in `client.collect` is `action`. The older keys still work, as do `fields.lines`, `fields.add` and `fields.never.lines` entries for `client.event` and rules that name its `event` field, but a published `'event' => 'client.event'` message no longer sets the line's name. To keep the older line name, set `client.messages.action` to `client.event`. A page loaded before the upgrade still posts the older form, which is written as `client.action`. `@devtime-ltd/observability-client` sends the new kind, so upgrade the Composer package before the npm one.
- **The artisan commands are under `observability-log:`.** `observability:heartbeat` is now `observability-log:heartbeat` and `observability:test-alert` is `observability-log:test-alert`; the old names are gone. Change the schedule entry that runs the heartbeat, and the name in `commands.ignore` if a published config lists it.

### Added

- **Export of lines to a store that accepts OTLP log records**, off until a channel uses it. The new `observability-log` log driver sends them over HTTP as JSON. It is not an OpenTelemetry SDK and emits no spans or metrics. The settings are under `export` in the config (`OBSERVABILITY_LOG_EXPORT_ENDPOINT`, `_HEADERS`, `_COMPRESSION`, `_TIMEOUT`, `_INLINE_TIMEOUT`, `_TRANSPORT`, `_SPOOL_PATH` and `_SPOOL_MAX_BYTES`), and a channel can override each one. The field list and deny lists are applied before anything is sent, to the resource as well. Sending needs the curl extension.
- **Two export transports.** `http`, the default, makes one attempt when the request, job or command ends and drops the lines, with a warning in PHP's error log, if it fails. `spool` writes to a file, and lines are kept and retried when the endpoint is unavailable or refuses the credentials. The spool directory and its files are private to the user that creates them; `export.spool_file_mode` opens them to a group.
- **`observability-log:export-daemon`** keeps sending the spool, **`observability-log:export`** makes one pass over it, and **`observability-log:export-check`** sends one `observability.check` line and prints the reply.
- `export.resource_attributes` maps further attribute names to values, sent with every exported line after the deny lists have been applied. The values under `service` win over the same names there.
- **`exceptions.query_bindings`** decides how the values in a failed query's message are written: `mask`, `show`, or `named`, which shows a value unless its column is banned or cannot be told. A value left out once is left out wherever the message repeats it. `exceptions.query_bindings_never` lists banned columns, and `exceptions.query_bindings_safe` the only ones to show, both by table (`'orders' => '*'`, `'users' => ['id', 'status']`) or by column. `ObservabilityLog::safeQueryTables()` returns the tables the safe list names.
- **`fields.never.values_except`** names fields the `fields.never.values` patterns do not apply to.
- `service.instance_id` (`OBSERVABILITY_LOG_SERVICE_INSTANCE_ID`), sent only by the export as `service.instance.id`. Unset, it is a UUID made from the host name.

### Changed

- Masking is no longer forced while `fields.enforce` is on when `exceptions.query_bindings` is set. Unset, nothing changes there: `fields.enforce` masks, and otherwise `exceptions.mask_query_bindings` decides.
- Masking a failed query now also replaces the values the database quotes in its own words, in the query's message and in that of the database exception beneath it, and strings and numbers written into the query itself. It removes the query's comments and writes at most its first 32 KB. In database text of a form it does not know, and in the message of any exception beneath the failed query, it replaces everything in quotes or round brackets.
- `monolog/monolog` `^3.0` is now a declared requirement. The package already used it through Laravel.
- A config published from an earlier version lacks the new `export` and `service.instance_id` keys until they are added. Without its own `export` section it uses the package's, so the variables above still work. A published `service` section is used as it stands, so `OBSERVABILITY_LOG_SERVICE_INSTANCE_ID` is not read until `instance_id` is added to it.

### Fixed

- Under the `strict` preset with `fields.enforce` on, a `client.error` entry no longer carries the error message or page addresses in `stack` and `source`. `source` is left out, and `stack` keeps only its frames, each with the function, file name, line and column.
- An `http.outgoing` entry for a failed connection no longer carries the query string of the address in its exception message, unless `outgoing_http.capture_query_string` is on. The same holds for a web address (`http`, `https`, `ws` or `wss`) in the message of any exception, on `error.exception`, its `previous` chain, `job.attempt` and `schedule.task`.
- A user and password written into the address of an outgoing request no longer appear in `url.full` or `url.path` (`url` and `path` under the older names), nor in an address of any scheme in those exception messages.
- A `fields.never` or `fields.shapes` rule for an OpenTelemetry name no longer reaches an unrelated field that shares its older name. `http.response.status_code` leaves the `status` of a job alone, and `exception.type` its `class`. This applies to `status`, `method`, `scheme`, `host`, `route`, `class`, `file`, `line`, `code` and `trace`, whose two names now cover each other only on the lines that rename them, at any depth there. If a rule was meant to cover them elsewhere, add the older name: `status` on `job.attempt`, `console.command` and `schedule.task`; `class` on `job.queued` and `job.attempt`; `host` on the browser lines; `line` on `client.error`; and any of them on a line of your own. The names for the user, the client address, the user agent, the address, path and query string, a message, the response size and the route pattern still cover each other on every line and at any depth.
- An older name in `fields.always` stands for the OpenTelemetry name on the lines that rename the field, as it does in `fields.lines` and `fields.add`. Under the default names, `'always' => ['message']` therefore now keeps the message of an `error.exception` line, so an application on the `strict` preset that wants no exception messages should not list `message` there.
- `fields.shapes` checks a number or a boolean as its text, so `/3/` keeps the integer `3`. It used to drop them whatever the pattern.
- A name with dots in `fields.never` matches at any depth, written flat or nested. `patient.name` was removed only at the top of a line.
- Under the `strict` preset, a browser error's type is kept only when it looks like a class name, `viewport` only when it is a size, and `page_id` and `trace_id` on a browser line only when they have the form of an id.

## [0.8.0] - 2026-12-29

Everything added here is off until switched on: with an untouched config, entries are what 0.7.0 writes. The exceptions are the three fixes at the end.

### Added

- **Trace context** (`trace.mint`). The package makes a W3C trace id for each request, command and scheduled task, and a span id for each unit of work, so entries carry `trace_id`, `span_id`, `parent_span_id` and `started_at` and lay out as a tree. Queued jobs continue the trace of whatever dispatched them. An id from outside is ignored unless `trace.accept` lists `traceparent`; a `traceparent` header is sent only to hosts in `trace.propagate_to`; `trace.response_header` echoes the trace id to the client.
- **Field list** (`fields`). With `enforce` on, an entry keeps only the fields listed for its message, including what hooks and Laravel's Context add, enforced on the channel so hand-written `Log::` lines there are held to it too. Two presets for the package's own entries, `standard` and `strict`; `lines` for your own messages; `shapes` for values that must match a pattern; `never` for field names and values that must not appear at all; `unlisted = throw` to fail a test on a stray field. `add` keeps extra fields on a message without restating its list, a key may be a pattern with `*` for hand-written messages that carry a value, and `scope = package` leaves records with no list alone so the list can be adopted in steps. `Support\EnforceFieldList` taps any other channel.
- **Deny lists** (`fields.never`). `never.lines` drops a field from one kind of line, with or without `enforce`. `never.query_parameters` replaces the value of a named query string parameter with `[redacted]` in the package's URL and query string fields, and in addresses quoted in exception messages, browser error messages and stacks. `never.use` lists classes implementing `Deny\DenyList` that supply entries for all of these; `Deny\CommonSecrets` ships with the package and can be extended.
- `never.values` patterns see a captured header, trace id or browser field before its byte limit cuts it. An invalid pattern stops the application booting, and one that cannot be run against a value counts as a hit for that value. Patterns are checked against array keys as well as values, and field names ignore case.
- While a deny rule is set, an exception object in a hand-written line's context is written as an array of its class, message, code, file, line, trace without arguments and previous chain, or dropped where the field list is enforced.
- The `standard` preset leaves out `url` and `path` (`url.full` and `url.path`) on every line, and keeps the route name and pattern. `fields.add` puts them back for a line.
- **Identity slots** (`identity`). Optional `session_id` and `pseudonym_id`, supplied through `ObservabilityLog::identify()` and checked against a pattern.
- **`session_id` refuses Laravel's own session id**, which is a credential, whether it comes through `identify()` or is already on a line.
- **OpenTelemetry names** (`naming = otel`). Renames the fields that have a semantic convention name (`status` becomes `http.response.status_code`); `http.route` is the matched route's URI pattern. `service.name`, `service.version` and `deployment.environment.name` are stamped on every entry when set, under either naming.
- **`ObservabilityLog::emit()` and `ObservabilityLog::alert()`.** Your own entries through the same pipeline as the sensors. An alert is a registered name (`alerts.names`) with the fields it may carry, written at `alerts.level` and marked `alert: true`.
- **`observability:heartbeat`** writes `scheduler.heartbeat`, and with `--queue` a `queue.heartbeat` carrying the time its job waited. **`observability:test-alert`** writes `alert.test`.
- `route_pattern` on `http.request` entries, when `fields.enforce` is on or `naming` is `otel`.
- **`ObservabilityLog::fake()`** for an application's own tests: records every line the package would write, after the ids, names and lists are applied, with `assertLogged`, `assertNotLogged`, `assertNothingLogged`, `assertLoggedTimes`, `assertAlerted`, `assertNotAlerted` and `logged`.
- `docs/convention.md`: the names, ids, presets and OpenTelemetry mapping, written so an application in another language can follow them.
- `exceptions.report_first`. On, the exception sensor runs ahead of the application's own report callbacks, so one that returns `false` (as Laravel Cloud's error tracking does) cannot stop `error.exception` being written. Off by default: such a callback still decides, as before.
- PHP 8.5 in the CI matrix.
- `exceptions.trace_arg_names`. With `trace_args` on, keys each argument by its parameter name, so `fields.never.fields` can remove one by name.
- `exceptions.fingerprint`. Adds `fingerprint` to `error.exception`: 16 hex characters from the exception class and the application file and function it came from, the same on every server and unchanged when line numbers move.
- `exceptions.mask_query_bindings`. Writes a failed query's message with its placeholders instead of the bound values, on `error.exception`, `job.attempt` and `schedule.task`. Always on while `fields.enforce` is on.

### Changed

- With `exceptions.trace_args` on (it is off by default), arguments are cut down: a string over 200 bytes is cut (`exceptions.trace_arg_max_bytes`), an array keeps 10 items and three levels, a call keeps 50 arguments, an object is its class name, an Eloquent model its class and key, and an argument marked `#[\SensitiveParameter]` is `[redacted]`. Shorter strings, numbers and small arrays of them are written as before.
- Under the `strict` preset with `fields.enforce` on, trace arguments are refused outright; `fields.add` can no longer bring them back.

### Fixed

- The string form of an exception's `trace` never carries argument values. It used PHP's `getTraceAsString()`, which includes the first characters of string arguments unless `zend.exception_ignore_args` is on, so an email address or token passed to a function could reach the log.
- The exception sensor is registered when the exception handler was resolved before the package booted. It was silently skipped before, so an application in that position starts getting `error.exception` entries it never had.
- A failing user lookup no longer costs the `http.request` or `error.exception` entry, which is written with `user_id` null. The lookup is skipped when the field list or a deny rule would drop `user_id` and no `extend` callback or `message` closure is set.

## [0.7.0] - 2026-08-15

### Breaking

- Dropped Laravel 11 support; the package now requires `^12.0|^13.0`. Laravel 11 is out of security support and Composer refuses to install any 11.x release, so the matrix could no longer verify the claim. Stay on 0.6.x if you are still on Laravel 11.

### Added

- `ClientSensor`, browser telemetry through the same log channels as every other sensor: unhandled JS errors and promise rejections (`client.error`), Core Web Vitals (`client.vital`), allowlisted custom events (`client.event`), and client-side pageviews for SPAs (`client.pageview`). Entries carry the trace ID of the request that rendered the page, so a browser error joins to its own `http.request` entry.
- `@observabilityClient` Blade directive, inlining a ~1.5 KB (gzipped) agent and its config, and exposing `window.observability` (`track`, `pageview`, `flush`, `captureError`) so a page with no build step can emit events. Renders nothing while the sensor is off, so it is safe in a shared layout. Accepts `['nonce' => ...]` for a CSP nonce and `['trace_id' => ...]` to override the resolved trace ID.
- `@devtime-ltd/observability-client` on npm, built from the same TypeScript source as the inlined agent, with `react` and `inertia` entry points for apps that route on the client.

### Notes

- `ClientSensor` is the only sensor that opens a public write endpoint, so it does not inherit the top-level `channel`: set `OBSERVABILITY_LOG_CLIENT_CHANNEL` to switch it on. The route exists only while it is on, so run `php artisan route:clear` after enabling it on an app that caches routes.
- Event names are allowlisted (`client.events`, empty by default) and the endpoint caps the body before decoding it, caps the batch before walking it, throttles per IP, and always answers `204`.
- Pageviews are off by default: a server-rendered page already logs an `http.request`.

## [0.6.0] - 2026-05-15

### Breaking

- Replaced `ObfuscateIp::level(int)` (a closure factory) with four named static methods: `ObfuscateIp::levelOne`, `levelTwo`, `levelThree`, `levelFour`. Use them as array callables (`[ObfuscateIp::class, 'levelTwo']`) so `obfuscate_ip` survives `php artisan config:cache` (which serialises via `var_export` and chokes on closures). Closures stored in config previously broke config caching silently for any user who tried it.
- The published `requests.obfuscate_ip` key is gone from `config/observability-log.php`. The key is now hoisted to the top level so it applies to every IP-capturing sensor. Per-sensor override still works (set `requests.obfuscate_ip` / `exceptions.obfuscate_ip` and the sensor's value wins). Republish or remove the stale line.

### Added

- Top-level `obfuscate_ip` config key, inherited by the `RequestSensor` and `ExceptionSensor` (the only sensors that capture an IP). Override per sensor by setting the same key inside that sensor's section. Callable signature is `fn (?string $ip, ?Illuminate\Http\Request $request = null): ?string`; the second arg enables route-aware masking. Existing one-arg callables still work (PHP silently drops the extra positional arg).
- Top-level `resolve_ip` config key for cases where the client IP arrives via a custom header chain that Laravel's trusted-proxy handling does not cover. Signature `fn (Illuminate\Http\Request $request): ?string`; the package falls back to `$request->ip()` when the callable throws or returns `null` / an empty string / any non-string value (and logs the throw via `Log::error`). Like `obfuscate_ip`, overridable per sensor.

### Fixed

- `ExceptionSensor` now applies `obfuscate_ip` to its `ip` field. Previously the key only existed under `requests`, so unhandled-exception entries always logged the raw IP.

## [0.5.1] - 2026-05-01

### Added

- `redirect_to` field on `http.request` entries when the response is a redirect (`Response::isRedirect()`: 201/301/302/303/307/308). Captures the raw `Location` header verbatim; emitted as `null` when the header is missing. Absent on non-redirect statuses.

## [0.5.0] - 2026-04-28

### Breaking

- `ExceptionSensor` now reads its log level from `failed_level` rather than `level`. Every unhandled exception is considered a failure, so the new key matches the semantic. The `exceptions.level` override no longer affects ExceptionSensor entries; if you previously set it, switch to `exceptions.failed_level` (or rely on the shared top-level `failed_level` default of `error`).

### Added

- `failed_level` config key (top-level default `'error'`, override per sensor) used by sensors with a failure state (`JobSensor`, `CommandSensor`, `ScheduledTaskSensor`) when emitting a `status: failed` entry. `RequestSensor` also uses it for 5xx response codes (4xx and 2xx still use `level`). `ExceptionSensor` uses it for every entry.
- `run_in_background` boolean field on every `schedule.task` entry so foreground vs background tasks are distinguishable from the entry alone (background entries from `schedule:finish` already lack `duration_ms` / `db_*`, but the explicit field is clearer).

## [0.4.0] - 2026-04-28

### Breaking

- Hoisted `channel`, `level`, `capture_headers`, `db_collect_queries`, `db_slow_query_threshold`, and `db_slow_queries_max_count` to top-level config keys. Each sensor inherits them; override per sensor by setting the same key inside that sensor's section. The defaults you used to set inside `requests` / `exceptions` / `jobs` no longer ship in the per-sensor sections of the published config.
- Renamed `observability-log.exceptions.trace_max_bytes` to `observability-log.exceptions.trace_string_max_bytes` to mirror `trace_args_max_frames` (the parallel cap on the array form). Rename in your published config.

### Added

- `CommandSensor` listens to `CommandStarting` / `CommandFinished` and emits one `console.command` entry per Artisan command invocation. Per-command DB query stats and `memory_peak_mb` use the same baseline-snapshot approach as `JobSensor` so long-lived workers (`schedule:work`, `queue:work` if not ignored) report attempt-specific values. Config section: `observability-log.commands.*` (`message`, `ignore`). Inherits the shared `channel`, `level`, `db_*` defaults.
- `ScheduledTaskSensor` listens to `ScheduledTaskStarting`, `ScheduledTaskFinished`, `ScheduledTaskFailed`, and `ScheduledTaskSkipped`, and emits one `schedule.task` entry per scheduled task execution. Status is `success`, `failed`, or `skipped` (the latter when a filter such as `withoutOverlapping()` prevented a due task from running). Carries `task`, `expression`, optional `timezone`, plus the same per-window `duration_ms` / `memory_peak_mb` / `db_*` measurement shape used by the other sensors. Config section: `observability-log.schedule.*` (`message`).

### Changed

- `EmitsEntries` now exposes a `sensorConfig($key, $default)` helper that reads a sensor-section key first then falls back to the same key at the package's top level. Each sensor declares a `CONFIG_PATH` constant so the helper knows which section to look in. `TracksDatabaseQueries` reuses the same helper.

## [0.3.0] - 2026-04-28

### Breaking

- Removed the public `RequestSensor::QUERY_LISTENER_BINDING` constant (added in v0.2.0). The DB query listener is now registered once by `ObservabilityLogServiceProvider`; use `ObservabilityLogServiceProvider::QUERY_LISTENER_BINDING` if you need to reference it from outside the package.
- Renamed DB query config keys to share the `db_` prefix of the fields they govern: `requests.collect_queries` -> `requests.db_collect_queries`, `requests.slow_query_threshold` -> `requests.db_slow_query_threshold`, `requests.slow_queries_max_count` -> `requests.db_slow_queries_max_count`. Same rename on `jobs.*`. Republish or rename in your published config.

### Added

- `JobSensor` listens to Laravel's queue lifecycle events and emits two structured entries: `job.queued` when a job is dispatched (one entry per dispatch), and `job.attempt` when a worker finishes or fails an attempt (one entry per attempt). `JobExceptionOccurred` and `JobFailed` are deduplicated so failed attempts produce exactly one entry. Registration is automatic through the service provider. Config section: `observability-log.jobs.*` (`channel`, `level`, `queued_message`, `attempt_message`, `db_collect_queries`, `db_slow_query_threshold`, `db_slow_queries_max_count`).
- Per-attempt DB query stats on `job.attempt` entries (`db_query_count`, `db_query_total_ms`, `db_slow_queries`) using the same controls as `RequestSensor`.
- `Throwable::context()` capture on `ExceptionSensor` entries, attached as `exception_context` on the root frame and `context` on each `previous[]` frame when present.

### Changed

- Extracted shared DB-query tracking logic into a `TracksDatabaseQueries` trait used by both `RequestSensor` and `JobSensor`. The trait owns the `measurements()` builder for `duration_ms`, `memory_peak_mb`, and the `db_*` fields, so both sensors emit identical-shape measurement payloads.
- The DB query listener is now a single shared `DB::listen()` registered by the service provider, dispatching to both sensors. Previously each sensor registered its own listener.
- `JobSensor` tracks attempt state per job instance (keyed by `spl_object_hash`) instead of a single in-flight attempt. Nested synchronous job dispatch (an outer job that calls `Queue::push(new Inner)` inside `fire()`) now logs both attempts correctly; previously the outer attempt was silently dropped.
- `JobSensor.memory_peak_mb` is now the memory peak gained during the attempt's window (delta from `memory_get_peak_usage()` at attempt start), not the cumulative process peak. On long-lived queue workers this fixes the previous behaviour where one heavy job's peak would be reported on every subsequent attempt.
- README tightened for v0.3.0: per-sensor "channel is driven by..." paragraphs dropped (the Quick start section already covers it), `RequestSensor` options collapsed to a single config block, `extend`/`using`/`message` subsections merged into one "Customising the entry" block per sensor, Octane bullets refreshed for the v0.3.0 architecture, and the header-capture wording corrected (job entries do not capture headers).

## [0.2.0] - 2026-04-20

### Breaking

- Renamed the middleware class `LogRequest` to `RequestSensor`. The static `::using()` / `::extend()` / `::message()` callbacks move to the new class unchanged.
- Env vars consolidated to two package-level toggles: `OBSERVABILITY_LOG_CHANNEL` (replaces `LOG_REQUESTS_CHANNEL`) and `OBSERVABILITY_LOG_CAPTURE_HEADERS`. `LOG_REQUESTS_MESSAGE` and `LOG_REQUESTS_LEVEL` are no longer env-backed and must be set in the published config file.
- Renamed DB-query stat fields on request entries: `query_count`, `query_total_ms`, `slow_queries` are now `db_query_count`, `db_query_total_ms`, `db_slow_queries`.

### Added

- `ExceptionSensor` hooks Laravel's exception reporter via `$handler->reportable()` and emits structured exception entries on the configured channel. Event name defaults to `error.exception`. Respects Laravel's `$dontReport` filter. Config section: `observability-log.exceptions.*`.
- Shared `trace_id` top-level field. Resolved via a configured callable, a configured header list (default `X-Request-Id`, `X-Trace-Id`, `X-Correlation-Id`), or `Context::get('trace_id')`. Capped at `observability-log.trace_id_max_length` bytes (default 128).
- Opt-in header capture on both sensors (`OBSERVABILITY_LOG_CAPTURE_HEADERS=true`). Captured headers are lowercased, emitted under `headers`, and values for `observability-log.redact_headers` entries are replaced with `[redacted]`. Default redact list: `authorization`, `cookie`, `set-cookie`, `proxy-authorization`, `x-csrf-token`, `x-xsrf-token`, `x-api-key`, `x-auth-token`, `x-access-token`, `x-session-token`. Per-value byte cap via `observability-log.header_value_max_length` (default 8192).
- Four new top-level fields on `RequestSensor` entries: `scheme`, `host`, `query_string`, `action`. `query_string` and `action` are omitted when empty.
- Per-request cap on `db_slow_queries` via `observability-log.requests.slow_queries_max_count` (default 100). A `['truncated' => 'N more slow queries dropped']` marker is appended when the cap is reached.
- Trace size controls on `ExceptionSensor`: `trace_max_bytes` (default 16384, truncates at the last frame boundary and is UTF-8 safe), `trace_args_max_frames` (default 50, appends a `['truncated' => 'after N frames']` marker), `previous_max_depth` (default 3, where `null` captures every level, `0` omits the field, positive int caps). All accept `null` or `0` to disable.
- `trace_args` config flag on `ExceptionSensor` (default `false`) to upgrade `trace` to the structured array form including argument values. Intentionally config-only. Requires `zend.exception_ignore_args=Off` in `php.ini` to observe arg values (PHP 7.4+ default is `On`).
- Channel config accepts either a comma-separated string or an array of strings. Whitespace is trimmed and empty entries are dropped.
- Long-running worker support (Octane, RoadRunner, Swoole). The DB query listener is lazily registered via a container-scoped flag so it does not accumulate across requests. User callbacks (`using`, `extend`, `message`, `trace_id` callable) run inside `try/catch`; throws fall back to the default and are logged via `Log::error()`.

### Changed

- `*Sensor` class-naming convention. Event names follow `{domain}.{event}`, lowercase dotted, two levels.

### Migrating from v0.1.0

1. Rename env vars: `LOG_REQUESTS_CHANNEL` becomes `OBSERVABILITY_LOG_CHANNEL` (package-level). `LOG_REQUESTS_MESSAGE` and `LOG_REQUESTS_LEVEL` are no longer env-backed; publish the config and edit `observability-log.requests.message` / `.level` (and the matching `exceptions` keys) there.
2. Update the middleware: replace `use DevtimeLtd\LaravelObservabilityLog\LogRequest;` with `use DevtimeLtd\LaravelObservabilityLog\RequestSensor;` and update the `->prepend(RequestSensor::class)` call. Rename any `LogRequest::using()` / `::extend()` / `::message()` calls in `AppServiceProvider`.
3. Update dashboard queries keyed on `query_count`, `query_total_ms`, or `slow_queries` to the `db_` prefixed names.
4. Republish the config if you had previously published it: `php artisan vendor:publish --tag=observability-log --force`.

## [0.1.0] - 2026-04-18

Initial release.

Extracted from [devtime-ltd/laravel-axiom-log](https://github.com/devtime-ltd/laravel-axiom-log) v0.3.0. The middleware is provider-agnostic and writes to any Laravel log channel, so it now lives in its own package.

- `LogRequest` middleware for structured request logging (method, URL, status, duration, query stats, memory, user, IP).
- `LogRequest::using()`, `LogRequest::extend()`, and `LogRequest::message()` callbacks for customising log entries.
- `ObfuscateIp` helper with four masking levels for IPv4 and IPv6.
- Database query tracking with configurable slow query threshold.
- Config moved to `config/observability-log.php` under a nested `requests` section to leave room for future sensors.

### Migrating from `devtime-ltd/laravel-axiom-log`

1. `composer require devtime-ltd/laravel-observability-log`
2. Update the middleware import from `DevtimeLtd\LaravelAxiomLog\LogRequest` to ~~`DevtimeLtd\LaravelObservabilityLog\LogRequest`~~ `DevtimeLtd\LaravelObservabilityLog\RequestSensor` (renamed in v0.2.0).
3. Republish the config: `php artisan vendor:publish --tag=observability-log` (the old `config/log-request.php` can be deleted).
4. ~~Existing `LOG_REQUESTS_*` env vars continue to work unchanged.~~ (env vars were renamed to `OBSERVABILITY_LOG_*` in v0.2.0; see the v0.2.0 migration above.)

[0.5.1]: https://github.com/devtime-ltd/laravel-observability-log/releases/tag/v0.5.1
[0.5.0]: https://github.com/devtime-ltd/laravel-observability-log/releases/tag/v0.5.0
[0.4.0]: https://github.com/devtime-ltd/laravel-observability-log/releases/tag/v0.4.0
[0.3.0]: https://github.com/devtime-ltd/laravel-observability-log/releases/tag/v0.3.0
[0.2.0]: https://github.com/devtime-ltd/laravel-observability-log/releases/tag/v0.2.0
[0.1.0]: https://github.com/devtime-ltd/laravel-observability-log/releases/tag/v0.1.0

<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Channel
    |--------------------------------------------------------------------------
    |
    | Default log channel for every sensor. Comma-separated values or an
    | array route to Log::stack(). Leave unset to disable the whole
    | package; override per sensor by setting "channel" inside that
    | sensor's section.
    |
    */

    'channel' => env('OBSERVABILITY_LOG_CHANNEL'),

    /*
    |--------------------------------------------------------------------------
    | Log level
    |--------------------------------------------------------------------------
    |
    | Default PSR-3 level used by every sensor. Override per sensor by
    | setting "level" inside that sensor's section.
    |
    */

    'level' => 'info',

    /*
    |--------------------------------------------------------------------------
    | Failure log level
    |--------------------------------------------------------------------------
    |
    | PSR-3 level used for entries that represent a failure: a failed
    | job attempt, a non-zero command exit, a failed scheduled task,
    | a 5xx HTTP response (RequestSensor), or any exception reported
    | through Laravel's exception handler (ExceptionSensor uses this
    | for every entry; every unhandled exception is considered a
    | failure). Override per sensor by setting "failed_level" inside
    | that sensor's section.
    |
    */

    'failed_level' => 'error',

    /*
    |--------------------------------------------------------------------------
    | Failures-only emission
    |--------------------------------------------------------------------------
    |
    | Only emit entries that represent a failure: 5xx requests, failed
    | job attempts, non-zero command exits, failed scheduled tasks,
    | 5xx outgoing HTTP responses, and every ConnectionFailed entry.
    | Routine "success" entries (and job.queued, scheduled skipped)
    | are dropped. Useful when overall log volume is high and only
    | error traffic is interesting. Override per sensor by setting
    | the same key inside that sensor's section.
    |
    */

    'failures_only' => false,

    /*
    |--------------------------------------------------------------------------
    | Header capture
    |--------------------------------------------------------------------------
    |
    | Default for the request and exception sensors. Header names listed
    | in "redact_headers" below have their values replaced with
    | "[redacted]". Override per sensor by setting "capture_headers"
    | inside that sensor's section.
    |
    */

    'capture_headers' => env('OBSERVABILITY_LOG_CAPTURE_HEADERS', false),

    /*
    |--------------------------------------------------------------------------
    | Header redaction
    |--------------------------------------------------------------------------
    |
    | Header names (case-insensitive) whose values are replaced with
    | "[redacted]" when a sensor captures headers.
    |
    */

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
    ],

    /*
    |--------------------------------------------------------------------------
    | Header value max length
    |--------------------------------------------------------------------------
    |
    | Byte cap for each captured header value. null or 0 disables.
    |
    */

    'header_value_max_length' => 8192,

    /*
    |--------------------------------------------------------------------------
    | Trace ID resolution
    |--------------------------------------------------------------------------
    |
    | Array of request header names (first non-empty wins) or a callable
    | fn (?Request): ?string. Falls back to Context::get('trace_id').
    | Closures break `php artisan config:cache`; use a static-method
    | callable instead, e.g. [App\Support\ResolveTraceId::class, 'resolve'].
    |
    */

    'trace_id' => [
        'X-Request-Id',
        'X-Trace-Id',
        'X-Correlation-Id',
    ],

    /*
    |--------------------------------------------------------------------------
    | Trace ID max length
    |--------------------------------------------------------------------------
    |
    | Byte cap for the resolved trace_id. null or 0 disables.
    |
    */

    'trace_id_max_length' => 128,

    /*
    |--------------------------------------------------------------------------
    | Client IP resolution
    |--------------------------------------------------------------------------
    |
    | Callable `fn (Request): ?string` for custom client-IP resolution
    | when trusted-proxy handling does not cover the relevant headers.
    | Falls back to $request->ip() on null / non-string / throw. Per-sensor
    | override. Applies to RequestSensor and ExceptionSensor.
    |
    */

    'resolve_ip' => null,

    /*
    |--------------------------------------------------------------------------
    | IP obfuscation
    |--------------------------------------------------------------------------
    |
    | Callable `fn (?string $ip, ?Request $request = null): ?string` applied
    | to the resolved IP before logging. Use a static-method callable
    | (e.g. [ObfuscateIp::class, 'levelTwo']) so the value survives
    | `php artisan config:cache`. Null logs IPs verbatim. Per-sensor
    | override. Applies to RequestSensor and ExceptionSensor.
    |
    */

    'obfuscate_ip' => null,

    /*
    |--------------------------------------------------------------------------
    | Database query collection
    |--------------------------------------------------------------------------
    |
    | Defaults shared by every sensor that supports DB query stats
    | (requests, jobs, commands). Override per sensor by setting the
    | same key inside that sensor's section.
    |
    */

    'db_collect_queries' => true,

    'db_slow_query_threshold' => 100, // null disables slow query collection

    // Cap the number of slow queries per window (request, attempt,
    // command). A ['truncated' => 'N more slow queries dropped']
    // marker is appended when exceeded. null or 0 disables.
    'db_slow_queries_max_count' => 100,

    /*
    |--------------------------------------------------------------------------
    | Trace context
    |--------------------------------------------------------------------------
    |
    | With "mint" on, the package makes a W3C trace id (32 hex) for each
    | request, command and scheduled task, and a span id (16 hex) for each
    | unit of work, so entries carry trace_id, span_id, parent_span_id and
    | started_at. Queued jobs continue the trace of whatever dispatched
    | them. The "trace_id" option above is then ignored: an id from outside
    | is only continued when "accept" lists "traceparent".
    |
    | "propagate_to" lists the outgoing hosts that are sent a traceparent
    | header ("api.example.com", "*.example.com"). "response_header" names
    | a response header that echoes the trace id, e.g. "X-Trace-Id".
    |
    */

    'trace' => [

        'mint' => env('OBSERVABILITY_LOG_TRACE_MINT', false),

        'accept' => [
            // 'traceparent',
        ],

        'propagate_to' => [],

        'response_header' => null,

    ],

    /*
    |--------------------------------------------------------------------------
    | Identity slots
    |--------------------------------------------------------------------------
    |
    | Optional ids the application supplies through
    | ObservabilityLog::identify(). Each slot is a regular expression the
    | value must match, or null to switch the slot off. A value that does
    | not match is dropped.
    |
    | "session_id" is an id the application makes up for one visit or one
    | app launch. Laravel's own session id is a credential and is refused.
    |
    */

    'identity' => [

        'session_id' => null, // e.g. '/\Asession_[0-9a-z]{26}\z/'

        'pseudonym_id' => null, // e.g. '/\Apseudonym_[0-9a-z]{26}\z/'

    ],

    /*
    |--------------------------------------------------------------------------
    | Service identity
    |--------------------------------------------------------------------------
    |
    | Stamped on every entry as service.name, service.version and
    | deployment.environment.name. A null value is left off.
    |
    */

    'service' => [

        'name' => env('OBSERVABILITY_LOG_SERVICE_NAME'),

        'version' => env('OBSERVABILITY_LOG_SERVICE_VERSION'),

        'environment' => env('OBSERVABILITY_LOG_SERVICE_ENVIRONMENT'),

    ],

    /*
    |--------------------------------------------------------------------------
    | Field naming
    |--------------------------------------------------------------------------
    |
    | "legacy" keeps the package's own field names. "otel" renames the
    | fields that have an OpenTelemetry semantic convention name
    | (status becomes http.response.status_code). Hooks always see the
    | legacy names; the rename happens after them.
    |
    */

    'naming' => env('OBSERVABILITY_LOG_NAMING', 'legacy'),

    /*
    |--------------------------------------------------------------------------
    | Field list
    |--------------------------------------------------------------------------
    |
    | With "enforce" on, an entry keeps only the fields listed for its
    | message, and everything else is dropped: the sensor's own fields,
    | whatever a hook added, and whatever Laravel's Context appended. The
    | list is applied to every record written to a channel the package
    | writes to, so a hand-written Log:: call on that channel is held to
    | it as well. "scope" set to "package" leaves alone a record whose
    | message has no list at all; "shapes" and "never" still apply to it.
    |
    | "preset" supplies lists for the package's own entries: "standard",
    | or "strict" (no user id, IP, user agent, URL, path, query string,
    | route parameters, exception message or exception context). "lines"
    | adds or replaces lists per message; a nested field is named with a
    | dot ("exception.class"). "add" names fields allowed on a message on
    | top of the list it already has. A key in "lines" or "add" may use
    | "*" to match a message that carries a value ("Fetch failed: *").
    | "always" names fields allowed on every entry besides the trace,
    | identity and service fields.
    |
    | "unlisted" is "drop", or "throw" to fail a test on a stray field.
    |
    | "shapes" maps a field name to a regular expression its value must
    | match; a value that does not is treated as unlisted.
    |
    | "never" is a deny list on top, checked whether or not "enforce" is
    | on: field names that must not appear at any depth, and regular
    | expressions no string value may match. A hit is dropped under
    | "drop" and thrown under "throw". A pattern that is not valid stops
    | the application booting.
    |
    | "never.lines" removes field names from one kind of line only. The key
    | is the line's name and may use "*"; every key that matches applies.
    | "never.query_parameters" names query string parameters whose values
    | read "[redacted]" in url, query_string, referer, referrer,
    | redirect_to, from, to and source, and in addresses quoted in
    | message, error_message and stack, under either naming.
    | "never.use" lists classes that implement Deny\DenyList and supply
    | entries for all of these, added to the ones written here. Extend
    | Deny\CommonSecrets to add your own to the shipped list.
    |
    */

    'fields' => [

        'enforce' => env('OBSERVABILITY_LOG_FIELDS_ENFORCE', false),

        'scope' => 'channel', // or 'package'

        'preset' => null,

        'lines' => [
            // 'flow.send.sent' => ['flow', 'step', 'send_id'],
        ],

        'add' => [
            // 'http.request' => ['tenant_id'],
        ],

        'always' => [],

        'unlisted' => env('OBSERVABILITY_LOG_FIELDS_UNLISTED', 'drop'),

        'shapes' => [
            // 'club_id' => '/\Aclub_[0-9a-z]{26}\z/',
        ],

        'never' => [

            'use' => [
                // \DevtimeLtd\LaravelObservabilityLog\Deny\CommonSecrets::class,
            ],

            'fields' => [],

            'values' => [],

            'query_parameters' => [],

            'lines' => [
                // 'http.request' => ['query_string'],
            ],

        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Alerts
    |--------------------------------------------------------------------------
    |
    | An alert is an entry with a registered name, written through
    | ObservabilityLog::alert() at its own level and marked "alert" so a
    | monitor can match it. "names" maps each alert name to the fields it
    | may carry; anything else is dropped, whether or not the field list
    | above is enforced.
    |
    */

    'alerts' => [

        'level' => 'error',

        'names' => [
            // 'payments.webhook.rejected' => ['provider', 'count'],
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Heartbeat
    |--------------------------------------------------------------------------
    |
    | "php artisan observability:heartbeat" writes one entry, for a
    | monitor that alerts when none has arrived. Schedule it every minute.
    | With --queue it also dispatches a job that writes the queue's own
    | heartbeat with the time it waited.
    |
    */

    'heartbeat' => [

        'message' => 'scheduler.heartbeat',

        'queue_message' => 'queue.heartbeat',

    ],

    /*
    |--------------------------------------------------------------------------
    | Request logging
    |--------------------------------------------------------------------------
    |
    | RequestSensor middleware. Emits "http.request" per request.
    |
    */

    'requests' => [

        'message' => 'http.request',

    ],

    /*
    |--------------------------------------------------------------------------
    | Exception logging
    |--------------------------------------------------------------------------
    |
    | Auto-registered through Laravel's ExceptionHandler. Respects
    | Laravel's $dontReport filter (ValidationException,
    | AuthenticationException, etc. do not appear).
    |
    */

    'exceptions' => [

        'message' => 'error.exception',

        'ignore' => [
            // e.g. \Illuminate\Auth\AuthenticationException::class
        ],

        // Run ahead of the application's own report callbacks, so one
        // that returns false (as Laravel Cloud's error tracking does)
        // cannot stop the entry. Off: such a callback still decides.
        'report_first' => env('OBSERVABILITY_LOG_EXCEPTIONS_REPORT_FIRST', false),

        // Depth of the "previous" exception chain.
        //   null: capture the full chain, unbounded.
        //   0 (or negative): omit the "previous" field entirely.
        //   positive int: cap at that many levels.
        'previous_max_depth' => 3,

        // Include the stack trace (as a string, argument values stripped).
        'trace' => true,

        // Upgrade "trace" to the structured array form from getTrace(),
        // including actual argument values. Off by default: arg values can
        // be secrets (passwords, API keys). See the README for the
        // zend.exception_ignore_args prerequisite.
        'trace_args' => false,

        // Cap on the number of frames emitted in the array form (only
        // used when trace_args is true). null or 0 disables; a
        // ['truncated' => 'after N frames'] marker is appended when
        // the cap is reached.
        'trace_args_max_frames' => 50,

        // With trace_args on, key each argument by its parameter name
        // instead of its position, so "fields.never.fields" can remove
        // one by name. An argument whose name cannot be found keeps its
        // position. The names are looked up only while an exception is
        // being reported.
        'trace_arg_names' => false,

        // Byte cap on each string argument (only used when trace_args is
        // true). null or 0 disables. Arrays are always kept to 10 items
        // and three levels, and an object is shown as its class name.
        'trace_arg_max_bytes' => 200,

        // Add "fingerprint": 16 hex characters from the exception class
        // and the application file and function it came from. Holds when
        // line numbers move, and across servers with different paths.
        'fingerprint' => false,

        // Leave the placeholders in a failed query's message instead of
        // the bound values Laravel puts there. Applies to jobs and
        // scheduled tasks as well. Always on while "fields.enforce" is
        // on. See the README for what it cannot reach.
        'mask_query_bindings' => false,

        // Byte cap on the string form of the trace. null or 0 disables.
        'trace_string_max_bytes' => 16384,

    ],

    /*
    |--------------------------------------------------------------------------
    | Job logging
    |--------------------------------------------------------------------------
    |
    | Emits "job.queued" when a job is dispatched and "job.attempt"
    | once per worker attempt (whether it succeeds or fails).
    |
    */

    'jobs' => [

        'queued_message' => 'job.queued',

        'attempt_message' => 'job.attempt',

    ],

    /*
    |--------------------------------------------------------------------------
    | Console command logging
    |--------------------------------------------------------------------------
    |
    | Emits "console.command" once per Artisan command that finishes
    | (whether successfully or with a non-zero exit code).
    |
    */

    'commands' => [

        'message' => 'console.command',

        // Skip specific command names. Useful for noisy or long-running
        // commands you do not want a log entry for, e.g. schedule:run
        // (fires every minute) or queue:work (never finishes normally).
        'ignore' => [
            // 'schedule:run',
            // 'schedule:work',
            // 'queue:work',
            // 'queue:listen',
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Scheduled task logging
    |--------------------------------------------------------------------------
    |
    | Emits "schedule.task" once per scheduled task execution: status
    | success, failed, or skipped (when the task was due but a filter
    | such as withoutOverlapping prevented it from running).
    |
    */

    'schedule' => [

        'message' => 'schedule.task',

    ],

    /*
    |--------------------------------------------------------------------------
    | Outgoing HTTP logging
    |--------------------------------------------------------------------------
    |
    | Emits "http.outgoing" once per outgoing HTTP request dispatched
    | through Laravel's Http facade (RequestSending / ResponseReceived /
    | ConnectionFailed events). Captures method, url, host, path,
    | status, response_size, duration_ms, and exception on
    | connection failure.
    |
    */

    'outgoing_http' => [

        'message' => 'http.outgoing',

        // Include the query string portion of the URL. Off by default
        // because outgoing query strings often carry API keys, OAuth
        // params, or signed-URL secrets you may not want logged.
        // When true, the full URL is emitted and the raw query is
        // also surfaced as a separate "query_string" field.
        'capture_query_string' => false,

        // Skip outgoing requests to these hosts entirely. Matches
        // the host portion case-insensitively. Useful for noisy or
        // sensitive destinations (e.g. an auth provider).
        'ignore_hosts' => [
            // 'login.example.com',
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Client logging
    |--------------------------------------------------------------------------
    |
    | Telemetry from the browser: unhandled JS errors, Core Web Vitals,
    | named custom events, and (for SPAs) client-side pageviews. Emits
    | "client.error", "client.vital", "client.event" and
    | "client.pageview".
    |
    | This is the one sensor that opens a public write endpoint, so it
    | does not inherit the top-level channel: set its own env var to
    | switch it on. The route is registered only while it is on, so
    | run "php artisan route:clear" after enabling if you cache routes.
    |
    | Entries carry the same trace_id as the request that rendered the
    | page, so a browser error joins to its "http.request" entry.
    |
    */

    'client' => [

        'channel' => env('OBSERVABILITY_LOG_CLIENT_CHANNEL'),

        'messages' => [
            'error' => 'client.error',
            'vital' => 'client.vital',
            'event' => 'client.event',
            'pageview' => 'client.pageview',
        ],

        // Path the browser posts to. Registered outside the "web" group:
        // sendBeacon cannot set headers, so there is no session or CSRF.
        'path' => '_observability',

        'middleware' => ['throttle:60,1'],

        // Kinds accepted. Pageviews are off because a server-rendered
        // page already logs an "http.request"; turn them on for an SPA,
        // where client-side routing never reaches the server.
        'collect' => ['error', 'vital', 'event'],

        // Allowlist for custom event names. Empty accepts none. Names
        // outside the list are dropped, so a stranger cannot write
        // arbitrary strings into your log stream.
        'events' => [
            // 'copy',
        ],

        // Fraction of vitals and pageviews the browser sends. Applied
        // client-side, so a sampled-out entry costs no request.
        'sample_rate' => 1.0,

        // Transport caps. A body over the byte cap is rejected before
        // it is decoded; a batch over the entry cap is truncated.
        'max_body_bytes' => 8192,
        'max_entries' => 20,

        // Per-field caps applied to whatever the browser sent.
        'stack_max_bytes' => 4096,
        'max_props' => 10,
        'prop_max_length' => 200,

    ],

];

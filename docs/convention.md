# Telemetry convention

Version 0.2, shipped with `laravel-observability-log` 0.9.0.

What an application writes about itself, how the lines are named and joined, and what they may carry. The package implements it for Laravel; an application in another language can follow the same rules and land in the same store beside it.

**Against OpenTelemetry.** The package emits OpenTelemetry log records using the semantic conventions' names; it is not an OpenTelemetry SDK and emits no spans or metrics. Section 8 gives the mapping from a line to a record. Lines may also be written to any other log channel under the same names, in that channel's own format. An application in a language with a workable OpenTelemetry SDK can use that directly and meet this convention through the names in section 5 and the mapping in section 8.

## 1. One line per unit of work

The system stream is made of wide lines: one structured entry for each unit of work, written when the unit finishes, carrying everything worth knowing about it. Metrics are counted from these lines, traces are joined from their ids, and logs are the lines themselves. There is no separate metrics pipeline.

| Line | Unit |
|---|---|
| `http.request` | An incoming request |
| `job.attempt` | One attempt of a queued job |
| `console.command` | A command |
| `schedule.task` | A scheduled task |
| `http.outgoing` | A call to another service |

Point lines record something that happened inside a unit: `error.exception`, `job.queued`, `client.error`, `client.vital`, `client.action`, `client.pageview`, `scheduler.heartbeat`, `queue.heartbeat`, and an application's own lines.

## 2. Names

- Lower case, dotted, snake_case within a segment.
- The first segment says whose line it is. `http.`, `job.`, `console.`, `schedule.`, `error.`, `client.`, `scheduler.`, `queue.` and `alert.` belong to the convention; an application never invents a name under them and uses its own areas for its own lines (`orders.export.finished`).
- A name never contains a value. Ids and values go in fields.
- A name must not reveal what a field would not be allowed to carry. Where group membership is sensitive, the name stays neutral and the group travels as an opaque id.

## 3. Ids

| Field | Form | On |
|---|---|---|
| `trace_id` | 32 lowercase hex, never all zeros (W3C Trace Context; a random UUID v4 without hyphens) | Every line |
| `span_id` | 16 lowercase hex | Every line written inside a unit |
| `parent_span_id` | 16 lowercase hex | Unit lines that are not the root |
| `started_at` | RFC 3339, UTC, milliseconds | Unit lines |

- A trace starts with each request, command and scheduled task. Background work continues the trace of whatever dispatched it, with the dispatcher's span as its parent.
- A unit line carries its own span. A point line carries the span of the unit it happened in.
- Between systems the ids travel in the `traceparent` header: `00-{trace_id}-{span_id}-01`. It is sent only to hosts the application lists, and an incoming one is continued only when the application opts in. An id from outside is otherwise never trusted.

## 4. Who a line points at

A line takes the lowest rung that still answers its question.

| Rung | Field | Rule |
|---|---|---|
| None | `trace_id` only | Always allowed |
| Session | `session_id` | A random id for one visit or one app launch, supplied by the application |
| Pseudonym | `pseudonym_id` | A random stand-in for one person, mapped to them only in the application's own database |
| Real id | `user.id` | Standard preset only |

A pseudonym is still personal data while its map exists. Both ids are random, never derived from the real id, and each has a pattern the value must match.

A `session_id` is made up for the lines alone. The id a web framework uses to recognise a signed-in visitor is a credential and never appears on a line.

## 5. Field names

OpenTelemetry semantic convention names wherever this convention adopts one, as flat dotted keys.

| Meaning | Field |
|---|---|
| Request method, response status | `http.request.method`, `http.response.status_code` |
| Matched route template, never the address asked for | `http.route` |
| Full URL, scheme, path, query, of the request or of the page a browser line came from | `url.full`, `url.scheme`, `url.path`, `url.query` |
| Host served or called | `server.address` |
| Response body size | `http.response.body.size` |
| Client address, user agent | `client.address`, `user_agent.original` |
| Signed-in user | `user.id` |
| Exception class, message, stack | `exception.type`, `exception.message`, `exception.stacktrace` |
| Source file and line | `code.file.path`, `code.line.number` |
| Service identity | `service.name`, `service.version`, `deployment.environment.name` |

Two of these, `user.id` and `http.response.body.size`, are marked Development by OpenTelemetry and may change. The others were Stable when this version was written.

`duration_ms`, `session_id`, `pseudonym_id` and the job, command and schedule fields have no stable convention name and keep their own. Nor has an exception's code: PHP's `getCode()` is `php.exception.code`.

A browser line (`client.error`, `client.vital`, `client.action`, `client.pageview`) writes the page's address and the visitor's as a request line does: `url.full`, `url.path`, `user_agent.original` and `client.address`. A browser error writes its message, class and stack as a server exception does: `exception.message`, `exception.type` and `exception.stacktrace`, so the line's name is what tells the two apart. Its other fields keep their own names, those an app on a device adds among them: OpenTelemetry's names for the version of an operating system or an app's build, a device model and a screen are marked Development. `host` is the host in the page's address, not the server that wrote the line, so it is not `server.address`.

The package writes the names above when its `naming` setting is left unset. Its older names (`method`, `status`, `route`) remain available to applications that already query them, by setting `naming` to `legacy`.

## 6. What a line may carry

Every kind of line has a fixed list of fields, and a line carries nothing outside it. The list is enforced where the line leaves the application, after anything else has had the chance to add to it, and a test fails when a line carries a stray field.

Two presets:

| | Standard | Strict |
|---|---|---|
| For | Applications whose logs may point at a user | Applications where a line must not point at a person or carry free text |
| Person | `user.id`, or a pseudonym | A session or pseudonym id at most |
| Address | Route name and pattern, query string | Route name and pattern only |
| IP address, user agent | Allowed (mask the IP) | Never |
| Exception | Class, message, stack | Class, file, line, stack |
| SQL of slow queries | Allowed | Never |
| Browser lines | Host, referrer, error message | Host, error type, stack frames with file names only |

On top of either, an application names what must never appear: field names, and patterns no value may match. A field name may be denied on every line or on one kind of line. A name that points at a person or holds an address or a message (`user.id`, `client.address`, `user_agent.original`, `url.full`, `url.path`, `url.query`, `exception.message`) is denied on every line and at any depth, under its older name as well. An older name that is an ordinary word (`status`, `class`, `host`, `line`) is covered by the OpenTelemetry name only on the lines that rename it. A query string parameter that carries a secret keeps its name and has its value replaced with `[redacted]`.

### Exceptions

- A failed query's message is written with its placeholders in the place of its values, or with only the values of columns the application allows. The same holds for a value the database quotes in its own part of the message.
- A stack carries no argument values by default, and never under the strict preset. Where an application turns them on, long values are cut, objects are shown as their class, and an argument the code marks as sensitive is written as `[redacted]`.
- `fingerprint`, when present, is 16 lowercase hex characters that group the same failure. It comes from the exception class, the file relative to the application's root and the function, and never from a line number.
- On a browser line `fingerprint` has the same form but its own recipe: the error class, the error type, and the file and function of the first frame of the app's own code, or the message with its variable parts removed. The message goes in only where the line may carry it, since a hash of it can be checked against a guess. The two are compared only within one kind of line.
- A browser stack may be mapped back to the original source before it is written and fingerprinted, with maps kept on the server and never published. `source_mapped` says whether it was. Nothing of the source code itself goes on a line.

## 7. Alerts

An alert is a line with a registered name. Each name lists the fields it may carry, is written at the alert level, and is marked `alert: true`. Whatever notifies a person (a monitor in the store) matches on the name or the mark, never on free text, so nothing reaches a notification that is not already a field on a line.

A heartbeat line each minute (`scheduler.heartbeat`, and `queue.heartbeat` with `wait_ms`) lets a no-data monitor notice a stopped scheduler, a stopped worker, or lines no longer arriving.

## 8. As an OpenTelemetry log record

An exported line is one log record. The package sends it over HTTP as JSON; the mapping is the same in any encoding.

| Part of the record | From the line |
|---|---|
| `timeUnixNano`, `observedTimeUnixNano` | When the line was written, the same value in both |
| `severityNumber`, `severityText` | Its level: `DEBUG` 5, `INFO` 9, `NOTICE` 10, `WARNING` 13, `ERROR` 17, `CRITICAL` 18, `ALERT` 19, `EMERGENCY` 21 |
| `eventName` | Its name, when it has the form in section 2 with at least two segments and is at most 256 characters. Free text is never put here |
| `body` | Its name or message, as a string, always |
| `traceId`, `spanId` | `trace_id` and `span_id`, when they have the form in section 3, and `spanId` only beside a `traceId`. An id in any other form stays an attribute |
| `flags` | 1 when `traceId` is set |
| Resource attributes | `service.name`, `service.version`, `deployment.environment.name`, `service.instance.id`, `service.namespace` |
| Attributes | Every other field, under its own name, including `parent_span_id` and `started_at` |

- A field moved to the record or the resource is not repeated as an attribute, and a null field is left out.
- Values keep their types. `user.id` is always a string.
- `service.name` is always sent, unless the application denies it. An application that has not set one sends `unknown_service:` and its runtime (`unknown_service:php`).
- `service.instance.id` is a version 5 UUID of the host name in the namespace `4d63009a-8d0f-11ee-aad7-4c796ed8e320`, unless the application sets its own.
- The schema address on the resource and the scope is `https://opentelemetry.io/schemas/1.43.0`.
- The rules in section 6 are applied before a record is made, and what an application denies is kept out of the resource as well.

## 9. What is not here

This convention calls its own output **lines** and **alerts**. It keeps the word "event" for an application's own records of what happened to a person or a group, which it does not hold.

- **The record of what people did.** Named product events live as rows in the application's own database, where one person's rows can be deleted. The system stream gets at most a thin line for each: its name, its id, an outcome and the trace id.
- **Retention and erasure.** Each store has its own clock and its own ending. The convention only makes them possible, by keeping people out of the lines.
- **The store.** Lines go to whatever the log channel ships to; nothing above names a vendor.

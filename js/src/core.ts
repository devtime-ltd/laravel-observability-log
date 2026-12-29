export type Kind = "error" | "vital" | "action" | "pageview";

export interface Config {
    /** Path the entries are POSTed to. */
    endpoint: string;
    /** Kinds the server accepts. Anything else is dropped before it is sent. "event" is the older name for "action". */
    collect?: (Kind | "event")[];
    /** Fraction of vitals and pageviews to send, 0 to 1. */
    sample?: number;
    /** Trace id of the request that rendered the page, so entries join to it. */
    trace_id?: string | null;
    /** Server's body cap. A batch over it is split rather than rejected whole. */
    max_bytes?: number;
    /** Most errors one running page sends, 10 unless set. Later ones are dropped without a request. */
    max_errors?: number;
}

type Entry = Record<string, unknown> & { kind: Kind };

const VITAL_THRESHOLDS: Record<string, [number, number]> = {
    LCP: [2500, 4000],
    CLS: [0.1, 0.25],
    INP: [200, 500],
    TTFB: [800, 1800],
    FCP: [1800, 3000],
};

let config: Config | null = null;
let beacon = false;
let queue: Entry[] = [];
let reported: Record<string, boolean> = {};
let pageId = "";
let lastUrl = "";
let errorCount = 0;
let lastError = "";

const collects = (kind: Kind): boolean =>
    !!config && (!config.collect || config.collect.some((k) => k === kind || (k === "event" && kind === "action")));

const sampled = (): boolean => Math.random() < (config?.sample ?? 1);

const id = (): string =>
    Math.random().toString(36).slice(2, 10) + Date.now().toString(36);

function enqueue(entry: Entry, immediate = false): void {
    if (!config || !collects(entry.kind)) return;

    queue.push({
        page_id: pageId,
        trace_id: config.trace_id ?? null,
        url: location.href,
        referrer: document.referrer || null,
        viewport: { w: innerWidth, h: innerHeight },
        ...entry,
    });

    if (immediate || queue.length >= 10) flush();
}

export function flush(): void {
    if (!config || !queue.length) return;

    const batch = queue;
    queue = [];
    send(batch);
}

/** Halves a batch too big for the server rather than losing all of it. */
function send(entries: Entry[]): void {
    let body: string;

    try {
        body = JSON.stringify({ entries });
    } catch {
        // A prop the caller passed is circular or a BigInt. Dropping it beats
        // throwing out of the click handler that produced it.
        return;
    }

    // The server caps UTF-8 bytes; String.length counts UTF-16 code units, so
    // one emoji would slip past here and be rejected there.
    const blob = typeof Blob === "function" ? new Blob([body], { type: "application/json" }) : null;
    const size = blob ? blob.size : body.length;
    const cap = config?.max_bytes ?? 0;

    if (cap && size > cap) {
        if (entries.length < 2) return;

        const half = Math.ceil(entries.length / 2);
        send(entries.slice(0, half));
        send(entries.slice(half));

        return;
    }

    transmit(body, blob);
}

function transmit(body: string, blob: Blob | null): void {
    try {
        if (beacon && navigator.sendBeacon && blob) {
            if (navigator.sendBeacon(config!.endpoint, blob)) return;
        }

        void fetch(config!.endpoint, {
            method: "POST",
            body,
            // text/plain keeps a cross-origin send a simple request, with no preflight.
            headers: { "Content-Type": beacon ? "application/json" : "text/plain;charset=UTF-8" },
            keepalive: true,
            credentials: "omit",
        }).catch(() => {});
    } catch {
        // Telemetry must never break the page it is measuring.
    }
}

/** A named action from the allowlist the server was configured with. */
export function track(name: string, props?: Record<string, unknown>): void {
    enqueue({ kind: "action", name, props });
}

/** Call from an SPA router. The first one is reported as a full load. */
export function pageview(url?: string): void {
    const to = url ?? location.href;
    const from = lastUrl;

    if (to === from) return;

    lastUrl = to;

    if (sampled()) {
        enqueue({ kind: "pageview", from: from || document.referrer || null, to, nav_type: from ? "spa" : "load" });
    }
}

function reportError(fields: Record<string, unknown>): void {
    if (!collects("error") || errorCount >= (config!.max_errors ?? 10)) return;

    const stack = String(fields.stack ?? "");
    // Chrome's first line repeats the message, so the first frame is what tells two errors apart.
    const frame = /^\s*at .*|^.*@.*:\d+$/m.exec(stack)?.[0] ?? stack.split("\n")[0];
    const key = [fields.type, fields.message, frame, fields.source, fields.line, fields.col].join("\n");

    if (key === lastError) return;

    lastError = key;
    errorCount++;

    enqueue({ kind: "error", ...fields }, true);
}

const text = (value: unknown): string | undefined => (typeof value === "string" ? value : undefined);

/** Anything can be thrown, and reading it can throw in turn. */
function describe(error: any, fallback: string): { message: string; type?: string; stack?: string } {
    try {
        return { message: String(error?.message ?? error ?? fallback), type: text(error?.name), stack: text(error?.stack) };
    } catch {
        return { message: fallback };
    }
}

/** Report an error you caught yourself, from a boundary or a try/catch. */
export function captureError(error: unknown, handled = true): void {
    reportError({ ...describe(error, "Error"), handled });
}

/** Point subsequent entries at a new trace id, after an SPA visit. */
export function setTraceId(traceId: string | null): void {
    if (config) config.trace_id = traceId;
}

function watchErrors(): void {
    addEventListener("error", (e: ErrorEvent) => {
        reportError({
            ...describe(e.error, ""),
            message: e.message,
            source: e.filename,
            line: e.lineno,
            col: e.colno,
            handled: false,
        });
    });

    addEventListener("unhandledrejection", (e: PromiseRejectionEvent) => {
        const found = describe(e.reason, "Unhandled rejection");

        reportError({ ...found, type: found.type ?? "UnhandledRejection", handled: false });
    });
}

function vital(name: string, value: number): void {
    // A buffered observer replays an entry it already delivered, so without
    // this TTFB and FCP report twice on most loads.
    if (reported[name]) return;
    reported[name] = true;

    const [good, poor] = VITAL_THRESHOLDS[name];

    enqueue({
        kind: "vital",
        name,
        value,
        rating: value <= good ? "good" : value > poor ? "poor" : "needs-improvement",
    });
}

let pending: { observer: PerformanceObserver; cb: (entries: any[]) => void }[] = [];

function observe(type: string, cb: (entries: any[]) => void, extra?: Record<string, unknown>): void {
    try {
        const observer = new PerformanceObserver((list) => cb(list.getEntries()));

        observer.observe({ type, buffered: true, ...extra });
        pending.push({ observer, cb });
    } catch {
        // Unsupported entry type. The others still report.
    }
}

/**
 * An entry recorded just before the page hides can still be sitting in its
 * observer's queue, and that callback would arrive after the metrics were
 * final. Drain each one first.
 */
function drainObservers(): void {
    for (const { observer, cb } of pending) {
        try {
            if (typeof observer.takeRecords === "function") cb(observer.takeRecords());
        } catch {
            // Nothing to drain.
        }
    }
}

function watchVitals(): void {
    let lcp = 0;
    let cls = 0;
    let session = 0;
    let sessionStart = 0;
    let sessionLast = 0;
    const interactions = new Map<number, number>();

    observe("largest-contentful-paint", (entries) => {
        lcp = entries[entries.length - 1]?.startTime ?? lcp;
    });

    // CLS is the worst 5s session window, not the sum over the page: shifts
    // more than 1s apart, or beyond 5s from the window's start, open a new one.
    observe("layout-shift", (entries) => {
        for (const entry of entries) {
            if (entry.hadRecentInput) continue;

            if (session && entry.startTime - sessionLast < 1000 && entry.startTime - sessionStart < 5000) {
                session += entry.value;
            } else {
                session = entry.value;
                sessionStart = entry.startTime;
            }

            sessionLast = entry.startTime;
            cls = Math.max(cls, session);
        }
    });

    // INP is the slowest interaction, discounted by one candidate per 50
    // interactions, rather than the slowest single event.
    observe("event", (entries) => {
        for (const entry of entries) {
            if (!entry.interactionId) continue;

            interactions.set(
                entry.interactionId,
                Math.max(entry.duration, interactions.get(entry.interactionId) ?? 0)
            );
        }
    }, { durationThreshold: 40 });

    observe("paint", (entries) => {
        for (const entry of entries) {
            if (entry.name === "first-contentful-paint") vital("FCP", entry.startTime);
        }
    });

    observe("navigation", (entries) => {
        const ttfb = entries[0]?.responseStart;
        if (ttfb > 0) vital("TTFB", ttfb);
    });

    // The web vitals that only settle at the end of the page's life.
    onHidden(() => {
        if (lcp) vital("LCP", lcp);
        if (cls) vital("CLS", cls);

        const candidates = [...interactions.values()].sort((a, b) => b - a);
        const inp = candidates[Math.min(candidates.length - 1, Math.floor(interactions.size / 50))];

        if (inp) vital("INP", inp);
    });
}

let hiddenHandlers: (() => void)[] = [];

function onHidden(fn: () => void): void {
    hiddenHandlers.push(fn);
}

function runHidden(): void {
    const handlers = hiddenHandlers;
    hiddenHandlers = [];

    drainObservers();

    for (const fn of handlers) fn();
    flush();
}

// sendBeacon always sends credentials, so a cross-origin beacon fails CORS here.
function sameOrigin(endpoint: string): boolean {
    try {
        return new URL(endpoint, location.href).origin === location.origin;
    } catch {
        return false;
    }
}

export function init(options: Config | null | undefined): void {
    if (config || !options || !options.endpoint || typeof window === "undefined") return;

    config = options;
    beacon = sameOrigin(options.endpoint);
    pageId = id();
    lastUrl = "";
    errorCount = 0;
    lastError = "";
    reported = {};

    if (collects("error")) watchErrors();
    if (collects("vital") && sampled()) watchVitals();
    if (collects("pageview")) pageview();

    addEventListener("visibilitychange", () => {
        if (document.visibilityState === "hidden") runHidden();
    });
    addEventListener("pagehide", runHidden);
}

/** Test seam: drop all state so a suite can init again. */
export function reset(): void {
    config = null;
    beacon = false;
    queue = [];
    reported = {};
    pending = [];
    hiddenHandlers = [];
    lastUrl = "";
    errorCount = 0;
    lastError = "";
}

import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

let sent: { url: string; body: string; via: string; options?: any }[];

function payloads(): any[] {
    return sent.flatMap((s) => JSON.parse(s.body).entries);
}

function scriptTag(config: string | null): HTMLScriptElement {
    const el = document.createElement("script");
    if (config !== null) el.setAttribute("data-observability", config);

    Object.defineProperty(document, "currentScript", { configurable: true, get: () => el });

    return el;
}

async function loadAgent(): Promise<any> {
    vi.resetModules();
    await import("../src/auto");

    return (window as any).observability;
}

beforeEach(() => {
    sent = [];
    delete (window as any).__observability;
    delete (window as any).observability;

    (navigator as any).sendBeacon = vi.fn((url: string, blob: any) => {
        sent.push({ url, body: blob.__body, via: "beacon" });
        return true;
    });

    const RealBlob = globalThis.Blob;
    vi.stubGlobal(
        "Blob",
        class extends RealBlob {
            __body: string;
            constructor(parts: any[], options?: any) {
                super(parts, options);
                this.__body = String(parts[0]);
            }
        }
    );

    vi.stubGlobal("fetch", vi.fn((url: string, options: any) => {
        sent.push({ url, body: options.body, via: "fetch", options });
        return Promise.resolve({ ok: true });
    }));
});

afterEach(() => {
    delete (document as any).currentScript;
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

describe("agent loaded as a file", () => {
    it("inits from the config on its script tag", async () => {
        scriptTag(JSON.stringify({ endpoint: "/_observability", collect: ["event"], trace_id: "trace-1" }));

        const agent = await loadAgent();
        agent.track("copy");
        agent.flush();

        expect(payloads()[0]).toMatchObject({ name: "copy", trace_id: "trace-1" });
    });

    it.each(["tag", "page"])("reads the error limit from the config in the %s", async (place) => {
        const options = { endpoint: "/_observability", collect: ["error"], max_errors: 2 };

        if (place === "tag") scriptTag(JSON.stringify(options));
        else (window as any).__observability = options;

        const agent = await loadAgent();
        for (let i = 0; i < 5; i++) agent.captureError(new Error("e" + i));

        expect(payloads()).toHaveLength(2);
    });

    it("prefers a config written into the page", async () => {
        (window as any).__observability = { endpoint: "/inline", collect: ["event"] };
        scriptTag(JSON.stringify({ endpoint: "/tag", collect: ["event"] }));

        const agent = await loadAgent();
        agent.track("copy");
        agent.flush();

        expect(sent[0].url).toBe("/inline");
    });

    it.each([
        ["no attribute", null],
        ["empty", ""],
        ["not json", "{endpoint:"],
        ["a string", JSON.stringify("/_observability")],
        ["null", "null"],
        ["no endpoint", JSON.stringify({ collect: ["event"] })],
        ["endpoint not a string", JSON.stringify({ endpoint: ["/x"], collect: ["event"] })],
    ])("does not init when the tag config is unusable: %s", async (_name, config) => {
        scriptTag(config);

        const agent = await loadAgent();

        expect(() => agent.track("copy")).not.toThrow();
        agent.flush();

        expect(sent).toHaveLength(0);
    });

    it("does not init with no script tag at all", async () => {
        Object.defineProperty(document, "currentScript", { configurable: true, get: () => null });

        const agent = await loadAgent();
        agent.track("copy");
        agent.flush();

        expect(sent).toHaveLength(0);
    });
});

describe("cross-origin endpoint", () => {
    it("keeps json for a same-origin fetch when the beacon is refused", async () => {
        (navigator as any).sendBeacon = vi.fn(() => false);
        scriptTag(JSON.stringify({ endpoint: "/_observability", collect: ["event"] }));

        const agent = await loadAgent();
        agent.track("copy");
        agent.flush();

        expect(sent[0]).toMatchObject({ via: "fetch", options: { headers: { "Content-Type": "application/json" } } });
    });

    it("sends a same-origin batch as a beacon", async () => {
        scriptTag(JSON.stringify({ endpoint: location.origin + "/_observability", collect: ["event"] }));

        const agent = await loadAgent();
        agent.track("copy");
        agent.flush();

        expect(sent[0].via).toBe("beacon");
    });

    it("sends a cross-origin batch by fetch without credentials", async () => {
        scriptTag(JSON.stringify({ endpoint: "https://collect.example.com/_observability", collect: ["event"] }));

        const agent = await loadAgent();
        agent.track("copy");
        agent.flush();

        expect(navigator.sendBeacon).not.toHaveBeenCalled();
        expect(sent[0]).toMatchObject({ via: "fetch", url: "https://collect.example.com/_observability" });
        expect(sent[0].options).toMatchObject({
            method: "POST",
            credentials: "omit",
            keepalive: true,
            headers: { "Content-Type": "text/plain;charset=UTF-8" },
        });
        expect(JSON.parse(sent[0].body).entries[0].name).toBe("copy");
    });
});

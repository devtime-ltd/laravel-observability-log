import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { captureError, flush, init, reset, track } from "../src/core";

let sent: string[];

const config = { endpoint: "/_observability", collect: ["error", "action"] as ("error" | "action")[] };

const messages = (): string[] => sent.flatMap((body) => JSON.parse(body).entries).map((entry) => entry.message);

const failure = (message: string, stack: string, name = "TypeError") => ({ name, message, stack });

beforeEach(() => {
    sent = [];
    vi.stubGlobal("fetch", vi.fn((_url: string, options: any) => {
        sent.push(options.body);
        return Promise.resolve({ ok: true });
    }));
    (navigator as any).sendBeacon = vi.fn(() => false);
});

afterEach(() => {
    reset();
    vi.unstubAllGlobals();
});

describe("errors one page sends", () => {
    it("stops at ten unless told otherwise, without a request", () => {
        init(config);

        for (let i = 0; i < 25; i++) captureError(new Error("e" + i));

        expect(messages()).toEqual(Array.from({ length: 10 }, (_, i) => "e" + i));
        expect(fetch).toHaveBeenCalledTimes(10);
    });

    it("stops at the number in the config", () => {
        init({ ...config, max_errors: 2 });

        for (let i = 0; i < 5; i++) captureError(new Error("e" + i));

        expect(messages()).toEqual(["e0", "e1"]);
    });

    it("leaves the other kinds alone once the limit is reached", () => {
        init({ ...config, max_errors: 1 });

        captureError(new Error("a"));
        captureError(new Error("b"));
        track("copy");
        flush();

        expect(sent.flatMap((body) => JSON.parse(body).entries).map((entry) => entry.kind)).toEqual(["error", "action"]);
    });

    it("sends an error thrown in a loop once and does not count the repeats", () => {
        init({ ...config, max_errors: 2 });

        for (let i = 0; i < 50; i++) captureError(failure("same", "TypeError: same\n    at tick (https://a.test/x.js:1:2)"));
        captureError(new Error("other"));

        expect(messages()).toEqual(["same", "other"]);
    });

    it("sends an error again once another came between", () => {
        init(config);

        for (const message of ["a", "b", "a"]) captureError(failure(message, "at f (https://a.test/x.js:1:2)"));

        expect(messages()).toEqual(["a", "b", "a"]);
    });

    it.each([
        ["type", failure("m", "at f (https://a.test/x.js:1:2)", "RangeError")],
        ["message", failure("n", "at f (https://a.test/x.js:1:2)")],
        ["first frame", failure("m", "TypeError: m\n    at g (https://a.test/x.js:3:4)")],
        ["first frame in the other stack form", failure("m", "g@https://a.test/x.js:3:4")],
    ])("sends an error that differs in its %s", (_name, second) => {
        init(config);

        captureError(failure("m", "at f (https://a.test/x.js:1:2)"));
        captureError(second);

        expect(messages()).toHaveLength(2);
    });

    it.each([
        ["has no prototype", () => Object.create(null)],
        ["throws when its message is read", () => ({ get message() { throw new Error("boom"); } })],
        ["throws when its name is read", () => ({ message: "x", get name() { throw new Error("boom"); } })],
        ["throws when its stack is read", () => ({ message: "x", get stack() { throw new Error("boom"); } })],
        ["has a stack that cannot be text", () => ({ message: "x", stack: Object.create(null), name: Symbol("x") })],
        ["throws when it is made text", () => ({ toString() { throw new Error("boom"); } })],
    ])("reports an error that %s, and throws nothing", (_name, make) => {
        init({ ...config, max_errors: 3 });
        const rejection = Object.assign(new Event("unhandledrejection"), { reason: make() });
        const seen = vi.fn();
        addEventListener("error", seen);

        expect(() => captureError(make())).not.toThrow();
        dispatchEvent(rejection);
        removeEventListener("error", seen);

        expect(seen).not.toHaveBeenCalled();
        expect(messages()).toHaveLength(2);
    });

    it("sends a thrown string again when it came from another place", () => {
        init(config);
        const thrown = (filename: string, lineno: number) => new ErrorEvent("error", { message: "Uncaught oops", error: "oops", filename, lineno, colno: 1 });

        dispatchEvent(thrown("https://a.test/a.js", 10));
        dispatchEvent(thrown("https://a.test/b.js", 20));
        dispatchEvent(thrown("https://a.test/b.js", 20));

        expect(sent.flatMap((body) => JSON.parse(body).entries).map((entry) => entry.line)).toEqual([10, 20]);
    });

    it("counts uncaught errors and rejections too", () => {
        init({ ...config, max_errors: 1 });

        dispatchEvent(new ErrorEvent("error", { message: "first", error: new Error("first") }));
        dispatchEvent(new ErrorEvent("error", { message: "second", error: new Error("second") }));

        expect(messages()).toEqual(["first"]);
    });
});

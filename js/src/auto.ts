import { captureError, flush, init, pageview, track } from "./core";

// Entry point for the inlined build. The Blade directive writes the config
// immediately before this script, and a page with no build step needs a
// global to reach track() through.
const api = { track, pageview, flush, captureError };

type Options = Parameters<typeof init>[0];

type Global = Window & {
    __observability?: Options;
    observability?: typeof api;
};

const scope = window as Global;

// document.currentScript is only set while this file first runs.
function fromTag(): Options {
    try {
        const parsed = JSON.parse(document.currentScript?.getAttribute("data-observability") ?? "");

        return parsed && typeof parsed === "object" && typeof parsed.endpoint === "string" ? parsed : undefined;
    } catch {
        return undefined;
    }
}

scope.observability = api;

init(scope.__observability ?? fromTag());

<?php

namespace DevtimeLtd\LaravelObservabilityLog\Http;

use DevtimeLtd\LaravelObservabilityLog\ClientScript;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ClientScriptController
{
    public function __invoke(Request $request): Response
    {
        $source = ClientScript::source();

        if ($source === null) {
            return new Response('', 404);
        }

        $current = $request->query('v') === ClientScript::version();

        return new Response($source, 200, [
            'Content-Type' => 'application/javascript; charset=utf-8',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => $current ? 'public, max-age=31536000, immutable' : 'no-cache',
        ]);
    }
}

<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class AppApiBoundary
{
    public function handle(Request $request, Closure $next): Response
    {
        // Check before Laravel's global input transformations decode a JSON body.
        if ($request->is('internal/monitor/app-api/v1/*')) {
            $limit = $request->is('*/usage') ? 98304 : 65536;
            if ((int) $request->header('Content-Length') > $limit || strlen($request->getContent()) > $limit) {
                return response('', 413);
            }
            if (! $request->isMethod('POST') || $request->headers->has('Content-Encoding')) {
                return response('', 400);
            }
        }

        $response = $next($request);
        if ($request->is('monitor/app-api') || $request->attributes->get('monitor.api.private')) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }
}

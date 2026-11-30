<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Requirement 5: names the instance that answered (X-Served-By: app-2), so the load
 * test can count how requests were spread over the instances.
 *
 * Registered as global middleware, so errors (401, 404, 500) carry the header too.
 */
class AddServedByHeader
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        $response->headers->set('X-Served-By', (string) config('app.instance'));

        return $response;
    }
}

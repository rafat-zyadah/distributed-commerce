<?php

use App\Http\Middleware\AddServedByHeader;
use App\Http\Middleware\EnsureRole;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use PHPOpenSourceSaver\JWTAuth\Exceptions\JWTException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        [
            'prefix' => 'api',
            'middleware' => ['api', 'auth:api'],
        ]
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Requirement 5: requests reach the app through nginx. Trust it, so the client IP
        // (login rate limit, logs) is the real client and not nginx. The instances are not
        // published on the host, and nginx overwrites X-Forwarded-For, so it cannot be spoofed.
        $middleware->trustProxies(at: '*');

        // Requirement 5: every response names the instance that served it.
        $middleware->append(AddServedByHeader::class);

        $middleware->api(append: [
            SecurityHeaders::class,
        ]);

        $middleware->alias([
            'role' => EnsureRole::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*')
        );

        $exceptions->render(function (
            AuthenticationException $e,
            Request $request
        ): ?JsonResponse {
            return $request->is('api/*')
                ? response()->json([
                    'message' => 'Unauthenticated.',
                ], 401)
                : null;
        });

        $exceptions->render(function (
            JWTException $e,
            Request $request
        ): ?JsonResponse {
            return $request->is('api/*')
                ? response()->json([
                    'message' => 'Invalid or expired token.',
                ], 401)
                : null;
        });
    })
    ->create();

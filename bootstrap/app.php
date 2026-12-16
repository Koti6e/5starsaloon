<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use App\Http\Middleware\EnsurePasswordWasChanged;
use App\Http\Middleware\EnsureStaffSessionBeforeDailyCutoff;
use App\Http\Middleware\EnsureStaffLoginSelfieCaptured;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\EnsureUserRole;
use App\Http\Middleware\PreventAuthenticatedBackHistory;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
    web: __DIR__.'/../routes/web.php',
    api: __DIR__.'/../routes/api.php',
    commands: __DIR__.'/../routes/console.php',
    health: '/up',
)
    ->withMiddleware(function (Middleware $middleware): void {
        // Trust only the local reverse proxy. Do not trust forwarded host or arbitrary client IP headers.
        $middleware->trustProxies(
            at: '127.0.0.1,::1',
            headers: Request::HEADER_X_FORWARDED_PROTO,
        );

        $middleware->alias([
            'active' => EnsureUserIsActive::class,
            'auth.no-store' => PreventAuthenticatedBackHistory::class,
            'password.changed' => EnsurePasswordWasChanged::class,
            'staff.cutoff' => EnsureStaffSessionBeforeDailyCutoff::class,
            'staff.selfie' => EnsureStaffLoginSelfieCaptured::class,
            'role' => EnsureUserRole::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
    })->create();

<?php

use App\Http\Middleware\LogSlowRequests;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // OPS-67: log slow requests (web and api).
        $middleware->append(LogSlowRequests::class);

        // Browsers POST CSP violation reports without a CSRF token.
        $middleware->validateCsrfTokens(except: ['csp-report']);

        $middleware->web(append: [
            SecurityHeaders::class,
        ]);
        // Stripe signs its webhook calls (StripeWebhookController checks the
        // signature), so it can't send a CSRF token.
        $middleware->validateCsrfTokens(except: ['stripe/webhook']);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();

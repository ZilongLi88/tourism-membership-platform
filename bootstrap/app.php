<?php

use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\PrepareApplicationRequest;
use App\Http\Middleware\PreserveCustomerLoginName;
use App\Http\Middleware\RequirePortal;
use App\Support\Application\HttpErrors;
use App\Support\Application\SensitiveInput;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(PrepareApplicationRequest::class);
        $middleware->replace(TrimStrings::class, PreserveCustomerLoginName::class);
        $middleware->alias(['portal' => RequirePortal::class]);
        // Framework auth.session must use the same portal destinations as A0.
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('admin', 'admin/*') ? '/admin/login' : '/login');

        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        $middleware->web(append: [
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(SensitiveInput::FIELDS);
        $exceptions->report(function (Throwable $error): bool {
            if (app(HttpErrors::class)->report($error, request()) === false) {
                return false;
            }
            Log::error('Runtime operation failed.', [
                'exception_type' => $error::class, 'file' => basename($error->getFile()), 'line' => $error->getLine(),
            ]);

            return false;
        });
        $exceptions->render(fn (Throwable $error, Request $request) => app(HttpErrors::class)->render($error, $request));
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();

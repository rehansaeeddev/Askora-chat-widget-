<?php

use App\Jobs\EscalateStaleHandoffsJob;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withSchedule(function (Schedule $schedule): void {
        $schedule->job(new EscalateStaleHandoffsJob)->everyMinute();
    })
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: [
    'shopify_app_state',
    'shopify_app_state_sig',
    'shopify_session_id',
    'shopify_session_id_sig',

       ]);
    $middleware->validateCsrfTokens(except: [
        'apps/chat-widget/*',
    ]);

    $middleware->alias([
        'verify.shopify.proxy' => \App\Http\Middleware\VerifyShopifyProxySignature::class,
    ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
    })->create();

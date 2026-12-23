<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        then: static function (): void {
            \Illuminate\Support\Facades\Route::post('internal/monitor/app-api/v1/pair',
                \App\Monitoring\AppApi\Pairing::class);
            \Illuminate\Support\Facades\Route::post('internal/monitor/app-api/v1/{stream}',
                \App\Monitoring\AppApi\Ingest::class)->whereIn('stream', ['recovery', 'usage']);
        },
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(\App\Http\Middleware\AppApiBoundary::class);
        // ELB の後ろで動くため X-Forwarded-* を信頼する（これが無いと資産 URL が http:// になり、HTTPS ページで読み込まれない）
        $middleware->trustProxies(at: '*', headers: Request::HEADER_X_FORWARDED_FOR
            | Request::HEADER_X_FORWARDED_HOST
            | Request::HEADER_X_FORWARDED_PORT
            | Request::HEADER_X_FORWARDED_PROTO
            | Request::HEADER_X_FORWARDED_AWS_ELB);
        // 運用監視の取込 API は HMAC 認証（セッション外）のため CSRF 検証を除外する
        $middleware->validateCsrfTokens(except: ['internal/monitor/*']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();

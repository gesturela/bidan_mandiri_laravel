<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'auth.filter' => \App\Http\Middleware\AuthFilter::class,
            'role.filter' => \App\Http\Middleware\RoleFilter::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Semua error di /api/* selalu berbentuk JSON (termasuk 401 tanpa token)
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })
    ->create();

// Response JSON /api/* dibuat rapi (pretty print) hanya saat APP_ENV=local
$app->booted(function (): void {
    Event::listen(RequestHandled::class, function (RequestHandled $event): void {
        if (
            ! app()->isLocal()
            || ! $event->request->is('api/*')
            || ! $event->response instanceof JsonResponse
        ) {
            return;
        }

        $event->response->setEncodingOptions(
            $event->response->getEncodingOptions()
            | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        $event->response->headers->remove('Content-Length');
    });
});

return $app;
<?php

declare(strict_types=1);

use App\Exceptions\LedgerHttpException;
use App\Http\LedgerIdentity;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'authcheck' => LedgerIdentity::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (LedgerHttpException $e, Request $request) {
            if ($request->is('v1/ledger*') || $request->expectsJson()) {
                return $e->toResponse();
            }

            return null;
        });

        $exceptions->render(function (TokenMismatchException $e, Request $request) {
            if ($request->is('v1/ledger*') || $request->expectsJson()) {
                return response()->json([
                    'message' => '会话或 CSRF 令牌已失效，请刷新页面获取有效会话',
                ], 419);
            }

            return null;
        });

        $exceptions->render(function (HttpExceptionInterface $e, Request $request) {
            if ($request->is('v1/ledger*') && $e->getStatusCode() === 419) {
                return response()->json([
                    'message' => '会话或 CSRF 令牌已失效，请刷新页面获取有效会话',
                ], 419);
            }

            return null;
        });
    })
    ->create();

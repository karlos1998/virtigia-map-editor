<?php

use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->trimStrings(except: [
            fn (Request $request): bool => $request->is('administration/assets', 'administration/assets/*'),
        ]);

        $middleware->priority([
            \App\Http\Middleware\SetDynamicModelConnection::class,
            \Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
        ]);

        $middleware->web(append: [
            HandleInertiaRequests::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->render(function (QueryException $exception, Request $request): ?Response {
            if (! $request->isMethod('DELETE') || ($exception->errorInfo[0] ?? null) !== '23000') {
                return null;
            }

            $message = 'Nie można tego usunąć, ponieważ jest jeszcze używane w innym miejscu.';

            return $request->expectsJson()
                ? response()->json(['message' => $message], Response::HTTP_CONFLICT)
                : back()->withErrors(['message' => $message]);
        });

        $exceptions->respond(function (Response $response, Throwable $exception, Request $request) {
            if ($request->expectsJson()) {
                return $response;
            }

            $status = $response->getStatusCode();

            if ($status >= 400 && $status < 600) {
                return Inertia::render('Error', [
                    'status' => $status,
                ])
                    ->toResponse($request)
                    ->setStatusCode($status);
            }

            return $response;
        });
    })->create();

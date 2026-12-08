<?php

use App\Http\Middleware\VerifyChatbotCsrf;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        // PB002: route API publik (chatbot) berprefix /api dan tanpa CSRF.
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {

        $middleware->trustProxies(
            at: '*',
            headers: Request::HEADER_X_FORWARDED_FOR |
                Request::HEADER_X_FORWARDED_HOST |
                Request::HEADER_X_FORWARDED_PORT |
                Request::HEADER_X_FORWARDED_PROTO
        );

        $middleware->redirectGuestsTo(fn () => route('admin.login'));
        $middleware->redirectUsersTo(fn () => route('admin.dashboard'));

        // PB003: alias middleware CSRF khusus endpoint chatbot (double-submit cookie).
        $middleware->alias([
            'chatbot.csrf' => VerifyChatbotCsrf::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // PB003: respons 429 konsisten (JSON + pesan) untuk endpoint chatbot.
        $exceptions->render(function (ThrottleRequestsException $e, Request $request) {
            if (! $request->is('api/chatbot/*')) {
                return null;
            }

            $headers = $e->getHeaders();
            $retryAfter = (int) ($headers['Retry-After'] ?? 60);

            return response()->json([
                'success' => false,
                'message' => "Terlalu banyak permintaan. Silakan coba lagi dalam {$retryAfter} detik.",
                'retry_after' => $retryAfter,
            ], 429, $headers);
        });

        // PB003 MessageGuard: respons 422 seragam untuk endpoint chatbot.
        // "message" berisi kesalahan pertama agar widget bisa langsung menampilkannya.
        $exceptions->render(function (ValidationException $e, Request $request) {
            if (! $request->is('api/chatbot/*')) {
                return null;
            }

            $errors = $e->errors();

            return response()->json([
                'success' => false,
                'message' => collect($errors)->flatten()->first() ?? 'Data yang dikirim tidak valid.',
                'errors' => $errors,
            ], 422);
        });

        $exceptions->render(function (HttpException $e, Illuminate\Http\Request $request) {
            if ($e->getStatusCode() === 419) {
                if ($request->expectsJson()) {
                    return response()->json(['message' => 'CSRF token mismatch. Sesi telah kedaluwarsa.'], 419);
                }

                $target = $request->is('admin*') ? route('admin.login') : url()->previous('/');

                return redirect()->to($target)
                    ->withInput($request->except('password', 'password_confirmation', 'captcha', '_token'))
                    ->withErrors(['email' => 'Sesi Anda telah kedaluwarsa atau halaman terlalu lama tidak aktif. Token telah diperbarui, silakan coba masuk kembali.']);
            }
        });
    })->create();

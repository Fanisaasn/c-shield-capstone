<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Proteksi CSRF untuk endpoint chatbot anonim (PB003).
 *
 * Karena route chatbot berada di grup "api" (tanpa session & tanpa CSRF
 * bawaan Laravel), proteksi memakai pola double-submit cookie:
 * - GET /api/chatbot/init mengeset cookie chatbot_csrf + mengembalikan nilainya.
 * - POST /api/chatbot/messages wajib mengirim nilai yang sama di header X-CSRF-TOKEN.
 * Cookie dan header dibandingkan dengan hash_equals agar aman dari timing attack.
 *
 * Cookie sengaja tidak HttpOnly supaya widget JavaScript bisa membacanya.
 */
class VerifyChatbotCsrf
{
    // Nama cookie dan header yang dipakai bersama oleh controller, middleware, dan test.
    public const COOKIE = 'chatbot_csrf';

    public const HEADER = 'X-CSRF-TOKEN';

    public function handle(Request $request, Closure $next): Response
    {
        $cookie = (string) $request->cookie(self::COOKIE);
        $header = (string) $request->header(self::HEADER);

        // Tolak bila salah satu kosong atau nilainya tidak identik.
        if ($cookie === '' || $header === '' || ! hash_equals($cookie, $header)) {
            return response()->json([
                'success' => false,
                'message' => 'CSRF token mismatch. Muat ulang halaman chatbot lalu coba lagi.',
            ], 419);
        }

        return $next($request);
    }
}

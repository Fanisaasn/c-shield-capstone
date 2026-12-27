<?php

use App\Http\Controllers\ChatbotController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API publik C-SHIELD
|--------------------------------------------------------------------------
|
| Route di sini didaftarkan melalui bootstrap/app.php (parameter "api")
| sehingga otomatis berprefix /api dan memakai grup middleware "api".
|
| PB003 menambahkan dua lapis proteksi:
| - throttle:chatbot  → batas per sesi anonim + per IP (AppServiceProvider).
| - chatbot.csrf      → validasi token CSRF double-submit untuk request POST.
|
*/

// Grup endpoint chatbot anonim (PB002 & PB003).
Route::prefix('chatbot')->name('api.chatbot.')->group(function () {
    // Task 18: membuat sesi anonim + welcome message, quick reply, dan riwayat.
    // Endpoint ini juga yang mengeset cookie chatbot_csrf untuk request berikutnya.
    Route::get('/init', [ChatbotController::class, 'init'])
        ->middleware('throttle:chatbot')
        ->name('init');

    // Task 19: mengirim pesan dan mencatat percakapan ke chat_messages.
    // Throttle dijalankan lebih dulu, lalu token CSRF wajib cocok.
    Route::post('/messages', [ChatbotController::class, 'messages'])
        ->middleware(['throttle:chatbot', 'chatbot.csrf'])
        ->name('messages');

    // PB008: menilai jawaban bot (helpful / not_helpful) yang tersimpan di chat_messages.
    Route::post('/messages/{message}/rating', [ChatbotController::class, 'rate'])
        ->whereNumber('message')
        ->middleware(['throttle:chatbot', 'chatbot.csrf'])
        ->name('messages.rating');
});

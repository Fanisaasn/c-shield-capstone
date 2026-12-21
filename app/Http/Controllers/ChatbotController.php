<?php

namespace App\Http\Controllers;

use App\Http\Middleware\VerifyChatbotCsrf;
use App\Models\ChatMessage;
use App\Services\ChatbotService;
use App\Services\MessageGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Endpoint publik chatbot anonim (PB002).
 * Route didaftarkan di routes/api.php sehingga tidak memakai CSRF grup web.
 */
class ChatbotController extends Controller
{
    // Service diinjeksi lewat constructor agar mudah diganti/diuji.
    public function __construct(
        private readonly ChatbotService $chatbot,
        private readonly MessageGuard $guard,
    ) {}

    /**
     * GET /api/chatbot/init (task 18).
     * Membuat sesi anonim baru, atau melanjutkan sesi lama bila token dikirim.
     */
    public function init(Request $request): JsonResponse
    {
        // Balas 503 bila chatbot dinonaktifkan admin.
        if (! $this->chatbot->isEnabled()) {
            return $this->disabledResponse();
        }

        // Token dari query string hanya untuk melanjutkan sesi yang sudah ada.
        $existingToken = $request->query('session_token');

        [$session, $rawToken] = $this->chatbot->startSession(
            is_string($existingToken) ? $existingToken : null
        );

        // PB003: buat token CSRF double-submit. Nilai yang sama dikirim lewat
        // cookie dan payload JSON; client wajib mengirimnya di header saat POST.
        $csrfToken = Str::random(40);

        $payload = $this->chatbot->sessionPayload($session, $rawToken);
        $payload['csrf_token'] = $csrfToken;

        return response()->json([
            'success' => true,
            'data' => $payload,
        ])->withCookie(cookie(
            name: VerifyChatbotCsrf::COOKIE,
            value: $csrfToken,
            minutes: 120,
            path: '/',
            domain: null,
            secure: app()->environment('production'),
            httpOnly: false, // harus bisa dibaca widget JavaScript
            raw: false,
            sameSite: 'lax', // tahan request lintas situs, tetap jalan untuk fetch same-site
        ));
    }

    /**
     * POST /api/chatbot/messages (task 19).
     * Menyimpan pertanyaan User, menyusun jawaban, dan mencatat keduanya ke chat_messages.
     */
    public function messages(Request $request): JsonResponse
    {
        // Endpoint pesan juga ditutup saat chatbot dinonaktifkan.
        if (! $this->chatbot->isEnabled()) {
            return $this->disabledResponse();
        }

        // PB003 MessageGuard: tidak kosong, maks. 500 karakter, lalu disanitasi.
        // Gagal validasi dilempar sebagai 422 beserta pesan kesalahannya.
        $validated = $this->guard->validate($request->only(['session_token', 'message']));

        // Token harus milik sesi yang masih dikenal.
        $session = $this->chatbot->findSession($validated['session_token']);

        if ($session === null) {
            return response()->json([
                'success' => false,
                'message' => 'Sesi chatbot tidak ditemukan atau sudah berakhir.',
            ], 404);
        }

        // Simpan percakapan dan ambil pesan jawaban untuk dikirim ke client.
        [, $reply] = $this->chatbot->handleMessage($session, $validated['message']);

        return response()->json([
            'success' => true,
            'data' => [
                'message' => $this->chatbot->messagePayload($reply),
                // Statistik ringkas supaya widget bisa menampilkan jumlah pertanyaan.
                'session' => [
                    'question_count' => $session->question_count,
                    'last_activity_at' => $session->last_activity_at?->toIso8601String(),
                ],
            ],
        ]);
    }

    /**
     * PATCH /api/chatbot/messages/{message}/rating (PB010).
     * Menyimpan atau mengubah rating jawaban chatbot milik sesi yang sedang aktif.
     */
    public function rateMessage(Request $request, int $message): JsonResponse
    {
        if (! $this->chatbot->isEnabled()) {
            return $this->disabledResponse();
        }

        $validated = Validator::make($request->only(['session_token', 'rating']), [
            'session_token' => ['required', 'string'],
            'rating' => ['required', 'string', Rule::in(ChatMessage::RATINGS)],
        ], [
            'session_token.required' => 'Sesi chatbot tidak ditemukan. Muat ulang halaman lalu coba lagi.',
            'session_token.string' => 'Sesi chatbot tidak valid. Muat ulang halaman lalu coba lagi.',
            'rating.required' => 'Pilih salah satu penilaian jawaban.',
            'rating.in' => 'Penilaian hanya boleh "helpful" atau "not_helpful".',
        ])->validate();

        // Token harus milik sesi yang masih dikenal.
        $session = $this->chatbot->findSession($validated['session_token']);

        if ($session === null) {
            return response()->json([
                'success' => false,
                'message' => 'Sesi chatbot tidak ditemukan atau sudah berakhir.',
            ], 404);
        }

        $chatMessage = $this->chatbot->findMessage($message);

        if ($chatMessage === null) {
            return response()->json([
                'success' => false,
                'message' => 'Pesan chatbot tidak ditemukan.',
            ], 404);
        }

        // Pesan sesi lain tidak boleh dinilai walau ID-nya diketahui.
        if ((int) $chatMessage->chat_session_id !== (int) $session->id) {
            return response()->json([
                'success' => false,
                'message' => 'Pesan bukan milik sesi ini.',
            ], 403);
        }

        // Hanya jawaban chatbot (role assistant) yang bisa dinilai.
        if ($chatMessage->role !== 'assistant') {
            return response()->json([
                'success' => false,
                'message' => 'Hanya jawaban chatbot yang dapat dinilai.',
            ], 422);
        }

        $chatMessage = $this->chatbot->rateMessage($chatMessage, $validated['rating']);

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $chatMessage->id,
                'rating' => $chatMessage->rating,
                'rated_at' => $chatMessage->rated_at?->toIso8601String(),
            ],
        ]);
    }

    // Response standar saat chatbot nonaktif (dipakai semua endpoint).
    private function disabledResponse(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Chatbot sedang tidak aktif.',
        ], 503);
    }
}

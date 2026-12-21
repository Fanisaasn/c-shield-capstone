<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifyChatbotCsrf;
use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Models\DashboardSetting;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Pengujian PB010: endpoint PATCH /api/chatbot/messages/{message}/rating.
 * Validasi kepemilikan sesi, simpan/ubah rating & rated_at, dan respons
 * 403/404/419/422/503.
 */
class ChatbotRatingTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        ChatMessage::query()->delete();
        ChatSession::query()->delete();
        DashboardSetting::where('key', 'chatbot_enabled')->delete();
    }

    // Helper: buat sesi lewat endpoint init dan ambil token + pasangan CSRF-nya.
    private function initSession(): array
    {
        $response = $this->getJson('/api/chatbot/init');

        return [
            'token' => $response->json('data.session_token'),
            'csrf' => $response->json('data.csrf_token'),
        ];
    }

    private function sessionModel(array $session): ChatSession
    {
        return ChatSession::query()->byRawToken($session['token'])->firstOrFail();
    }

    private function createMessage(ChatSession $session, string $role = 'assistant'): ChatMessage
    {
        return $session->messages()->create([
            'role' => $role,
            'content' => $role === 'assistant' ? 'Jawaban chatbot.' : 'Pertanyaan pengguna.',
        ]);
    }

    // Helper: kirim PATCH rating dengan cookie + header CSRF yang benar.
    private function patchRating(array $session, int $messageId, array $payload)
    {
        return $this->withCredentials()
            ->withUnencryptedCookie(VerifyChatbotCsrf::COOKIE, $session['csrf'])
            ->withHeader(VerifyChatbotCsrf::HEADER, $session['csrf'])
            ->patchJson("/api/chatbot/messages/{$messageId}/rating", $payload);
    }

    public function test_rating_helpful_tersimpan_dengan_rated_at(): void
    {
        $session = $this->initSession();
        $message = $this->createMessage($this->sessionModel($session));

        $this->patchRating($session, $message->id, [
            'session_token' => $session['token'],
            'rating' => 'helpful',
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $message->id)
            ->assertJsonPath('data.rating', 'helpful');

        $message->refresh();
        $this->assertSame('helpful', $message->rating);
        $this->assertNotNull($message->rated_at);
    }

    public function test_rating_dapat_diubah_dan_rated_at_diperbarui(): void
    {
        $session = $this->initSession();
        $message = $this->createMessage($this->sessionModel($session));

        $this->travelTo(now()->startOfMinute());
        $this->patchRating($session, $message->id, [
            'session_token' => $session['token'],
            'rating' => 'helpful',
        ])->assertOk();
        $firstRatedAt = $message->fresh()->rated_at;

        $this->travel(5)->minutes();

        $this->patchRating($session, $message->id, [
            'session_token' => $session['token'],
            'rating' => 'not_helpful',
        ])->assertOk()
            ->assertJsonPath('data.rating', 'not_helpful');

        $message->refresh();
        $this->assertSame('not_helpful', $message->rating);
        $this->assertTrue($message->rated_at->greaterThan($firstRatedAt));
    }

    public function test_rating_tidak_valid_ditolak_422(): void
    {
        $session = $this->initSession();
        $message = $this->createMessage($this->sessionModel($session));

        $this->patchRating($session, $message->id, [
            'session_token' => $session['token'],
            'rating' => 'maybe',
        ])->assertStatus(422)
            ->assertJsonPath('success', false);

        // Tanpa field rating.
        $this->patchRating($session, $message->id, [
            'session_token' => $session['token'],
        ])->assertStatus(422);

        // Tanpa session_token.
        $this->patchRating($session, $message->id, [
            'rating' => 'helpful',
        ])->assertStatus(422);

        $this->assertNull($message->fresh()->rating);
        $this->assertNull($message->fresh()->rated_at);
    }

    public function test_token_sesi_tidak_dikenal_mengembalikan_404(): void
    {
        $session = $this->initSession();
        $message = $this->createMessage($this->sessionModel($session));

        $this->patchRating($session, $message->id, [
            'session_token' => str_repeat('a', 64),
            'rating' => 'helpful',
        ])->assertStatus(404)
            ->assertJsonPath('success', false);

        $this->assertNull($message->fresh()->rating);
    }

    public function test_pesan_tidak_ditemukan_mengembalikan_404(): void
    {
        $session = $this->initSession();

        $this->patchRating($session, 999999, [
            'session_token' => $session['token'],
            'rating' => 'helpful',
        ])->assertStatus(404)
            ->assertJsonPath('success', false);
    }

    public function test_pesan_milik_sesi_lain_ditolak_403(): void
    {
        $sessionA = $this->initSession();
        $sessionB = $this->initSession();

        $messageB = $this->createMessage($this->sessionModel($sessionB));

        $this->patchRating($sessionA, $messageB->id, [
            'session_token' => $sessionA['token'],
            'rating' => 'helpful',
        ])->assertStatus(403)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Pesan bukan milik sesi ini.');

        $this->assertNull($messageB->fresh()->rating);
    }

    public function test_pesan_user_tidak_dapat_dinilai_422(): void
    {
        $session = $this->initSession();
        $userMessage = $this->createMessage($this->sessionModel($session), 'user');

        $this->patchRating($session, $userMessage->id, [
            'session_token' => $session['token'],
            'rating' => 'helpful',
        ])->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->assertNull($userMessage->fresh()->rating);
    }

    public function test_tanpa_atau_dengan_csrf_tidak_cocok_ditolak_419(): void
    {
        $session = $this->initSession();
        $message = $this->createMessage($this->sessionModel($session));

        // Tanpa cookie & header CSRF.
        $this->patchJson("/api/chatbot/messages/{$message->id}/rating", [
            'session_token' => $session['token'],
            'rating' => 'helpful',
        ])->assertStatus(419);

        // Header tidak sama dengan cookie.
        $this->withCredentials()
            ->withUnencryptedCookie(VerifyChatbotCsrf::COOKIE, $session['csrf'])
            ->withHeader(VerifyChatbotCsrf::HEADER, 'token-palsu')
            ->patchJson("/api/chatbot/messages/{$message->id}/rating", [
                'session_token' => $session['token'],
                'rating' => 'helpful',
            ])->assertStatus(419);

        $this->assertNull($message->fresh()->rating);
    }

    public function test_rating_ditolak_503_saat_chatbot_nonaktif(): void
    {
        $session = $this->initSession();
        $message = $this->createMessage($this->sessionModel($session));

        DashboardSetting::setValue('chatbot_enabled', '0');

        $this->patchRating($session, $message->id, [
            'session_token' => $session['token'],
            'rating' => 'helpful',
        ])->assertStatus(503)
            ->assertJsonPath('success', false);

        $this->assertNull($message->fresh()->rating);
    }

    public function test_payload_pesan_dan_riwayat_memuat_rating_dan_rated_at(): void
    {
        $session = $this->initSession();
        $sessionModel = $this->sessionModel($session);

        $this->createMessage($sessionModel, 'user');
        $assistant = $this->createMessage($sessionModel, 'assistant');

        // Sebelum dinilai: field rating & rated_at bernilai null.
        $history = $this->getJson('/api/chatbot/init?session_token='.$session['token'])
            ->assertOk()
            ->json('data.history');

        $assistantPayload = collect($history)->firstWhere('id', $assistant->id);
        $this->assertArrayHasKey('rating', $assistantPayload);
        $this->assertArrayHasKey('rated_at', $assistantPayload);
        $this->assertNull($assistantPayload['rating']);
        $this->assertNull($assistantPayload['rated_at']);

        $this->patchRating($session, $assistant->id, [
            'session_token' => $session['token'],
            'rating' => 'helpful',
        ])->assertOk();

        // Setelah dinilai: riwayat init memulihkan pilihan rating.
        $history = $this->getJson('/api/chatbot/init?session_token='.$session['token'])
            ->assertOk()
            ->json('data.history');

        $assistantPayload = collect($history)->firstWhere('id', $assistant->id);
        $this->assertSame('helpful', $assistantPayload['rating']);
        $this->assertNotNull($assistantPayload['rated_at']);
    }
}

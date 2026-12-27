<?php

namespace Tests\Feature;

use App\Ai\Agents\CyberSecurityAgent;
use App\Http\Middleware\VerifyChatbotCsrf;
use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Models\DashboardSetting;
use App\Models\KnowledgeEntry;
use App\Services\RetrievalService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Pengujian PB008: endpoint POST /api/chatbot/messages/{message}/rating
 * untuk menyimpan penilaian pengguna (helpful / not_helpful) atas jawaban bot.
 */
class ChatbotRatingTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        // Bersihkan data chatbot dalam transaksi agar hitungan tidak terpengaruh data lokal.
        ChatMessage::query()->delete();
        ChatSession::query()->delete();
        KnowledgeEntry::query()->delete();
        DashboardSetting::where('key', 'chatbot_enabled')->delete();

        // Jangan pernah memanggil Gemini sungguhan dari test.
        CyberSecurityAgent::fake(fn (string $prompt) => 'Jawaban AI untuk: '.$prompt);

        // Retrieval diuji terpisah; cukup kembalikan satu bahan tetap.
        $this->mock(RetrievalService::class, function (MockInterface $mock) {
            $mock->shouldReceive('retrieve')->andReturn([[
                'chunk_id' => 1,
                'knowledge_entry_id' => 1,
                'title' => 'Mengenali Phishing',
                'content' => 'Phishing adalah upaya penipuan untuk mencuri data pribadi.',
                'source_url' => '/artikel/mengenali-phishing',
                'source_type' => 'article',
                'source_id' => 1,
                'score' => 0.91,
            ]]);
        });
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

    // Helper: kirim pesan lalu kembalikan id jawaban bot.
    private function sendMessage(array $session, string $message = 'Apa itu phishing?'): int
    {
        $response = $this->withCredentials()
            ->withUnencryptedCookie(VerifyChatbotCsrf::COOKIE, $session['csrf'])
            ->withHeader(VerifyChatbotCsrf::HEADER, $session['csrf'])
            ->postJson('/api/chatbot/messages', [
                'session_token' => $session['token'],
                'message' => $message,
            ])->assertOk();

        return $response->json('data.message.id');
    }

    // Helper: POST rating dengan cookie + header CSRF yang benar.
    private function postRating(array $session, int|string $messageId, array $payload)
    {
        return $this->withCredentials()
            ->withUnencryptedCookie(VerifyChatbotCsrf::COOKIE, $session['csrf'])
            ->withHeader(VerifyChatbotCsrf::HEADER, $session['csrf'])
            ->postJson("/api/chatbot/messages/{$messageId}/rating", [
                'session_token' => $session['token'],
                ...$payload,
            ]);
    }

    public function test_penilaian_helpful_tersimpan_di_pesan_assistant(): void
    {
        $session = $this->initSession();
        $messageId = $this->sendMessage($session);

        $this->postRating($session, $messageId, ['rating' => 'helpful'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.message.id', $messageId)
            ->assertJsonPath('data.message.role', 'assistant')
            ->assertJsonPath('data.message.rating', 'helpful');

        $message = ChatMessage::findOrFail($messageId);
        $this->assertSame('helpful', $message->rating);
        $this->assertNotNull($message->rated_at);
    }

    public function test_penilaian_dapat_diubah_dan_rated_at_diperbarui(): void
    {
        $session = $this->initSession();
        $messageId = $this->sendMessage($session);

        $this->postRating($session, $messageId, ['rating' => 'helpful'])->assertOk();
        $firstRatedAt = ChatMessage::findOrFail($messageId)->rated_at;

        $this->travel(5)->seconds();

        $this->postRating($session, $messageId, ['rating' => 'not_helpful'])
            ->assertOk()
            ->assertJsonPath('data.message.rating', 'not_helpful');

        $message = ChatMessage::findOrFail($messageId);
        $this->assertSame('not_helpful', $message->rating);
        $this->assertTrue($message->rated_at->greaterThan($firstRatedAt));
    }

    public function test_rating_tidak_valid_ditolak_422(): void
    {
        $session = $this->initSession();
        $messageId = $this->sendMessage($session);

        // Nilai rating di luar enum.
        $this->postRating($session, $messageId, ['rating' => 'love'])
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        // Tanpa rating.
        $this->postRating($session, $messageId, [])->assertStatus(422);

        // Tanpa session_token.
        $this->withCredentials()
            ->withUnencryptedCookie(VerifyChatbotCsrf::COOKIE, $session['csrf'])
            ->withHeader(VerifyChatbotCsrf::HEADER, $session['csrf'])
            ->postJson("/api/chatbot/messages/{$messageId}/rating", ['rating' => 'helpful'])
            ->assertStatus(422);

        // Validasi gagal tidak boleh mengubah rating.
        $message = ChatMessage::findOrFail($messageId);
        $this->assertNull($message->rating);
        $this->assertNull($message->rated_at);
    }

    public function test_rating_tanpa_csrf_ditolak_419(): void
    {
        $session = $this->initSession();
        $messageId = $this->sendMessage($session);

        // Helper sendMessage() menyimpan header/cookie CSRF di test case; bersihkan dulu.
        $this->flushHeaders()
            ->withUnencryptedCookies([VerifyChatbotCsrf::COOKIE => '']);

        $this->postJson("/api/chatbot/messages/{$messageId}/rating", [
            'session_token' => $session['token'],
            'rating' => 'helpful',
        ])->assertStatus(419)
            ->assertJsonPath('success', false);

        $this->assertNull(ChatMessage::findOrFail($messageId)->rating);
    }

    public function test_rating_dengan_token_sesi_tidak_dikenal_404(): void
    {
        $session = $this->initSession();
        $messageId = $this->sendMessage($session);

        $this->postRating(['token' => str_repeat('a', 64), 'csrf' => $session['csrf']], $messageId, ['rating' => 'helpful'])
            ->assertStatus(404)
            ->assertJsonPath('success', false);

        $this->assertNull(ChatMessage::findOrFail($messageId)->rating);
    }

    public function test_rating_pesan_milik_sesi_lain_ditolak_404(): void
    {
        $sessionA = $this->initSession();
        $messageId = $this->sendMessage($sessionA);

        $sessionB = $this->initSession();

        // Sesi B tidak boleh menilai jawaban milik sesi A.
        $this->postRating($sessionB, $messageId, ['rating' => 'helpful'])
            ->assertStatus(404)
            ->assertJsonPath('success', false);

        $this->assertNull(ChatMessage::findOrFail($messageId)->rating);
    }

    public function test_rating_pesan_user_ditolak_404(): void
    {
        $session = $this->initSession();
        $this->sendMessage($session);

        $userMessage = ChatMessage::where('role', 'user')->firstOrFail();

        $this->postRating($session, $userMessage->id, ['rating' => 'helpful'])
            ->assertStatus(404);

        $this->assertNull($userMessage->fresh()->rating);
    }

    public function test_rating_pesan_tidak_ada_ditolak_404(): void
    {
        $session = $this->initSession();

        $this->postRating($session, 999999, ['rating' => 'helpful'])
            ->assertStatus(404)
            ->assertJsonPath('success', false);

        // ID bukan angka juga tidak ditemukan.
        $this->postRating($session, 'abc', ['rating' => 'helpful'])
            ->assertStatus(404);
    }

    public function test_rating_ditolak_503_saat_chatbot_nonaktif(): void
    {
        $session = $this->initSession();
        $messageId = $this->sendMessage($session);

        DashboardSetting::setValue('chatbot_enabled', '0');

        $this->postRating($session, $messageId, ['rating' => 'helpful'])
            ->assertStatus(503);

        $this->assertNull(ChatMessage::findOrFail($messageId)->rating);
    }

    public function test_riwayat_init_memuat_rating_jawaban(): void
    {
        $session = $this->initSession();
        $messageId = $this->sendMessage($session);

        $this->postRating($session, $messageId, ['rating' => 'not_helpful'])->assertOk();

        $history = $this->getJson('/api/chatbot/init?session_token='.$session['token'])
            ->assertOk()
            ->json('data.history');

        $assistant = collect($history)->firstWhere('id', $messageId);

        $this->assertNotNull($assistant);
        $this->assertSame('not_helpful', $assistant['rating']);
    }
}

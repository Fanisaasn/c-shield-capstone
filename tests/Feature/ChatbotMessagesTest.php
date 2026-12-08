<?php

namespace Tests\Feature;

use App\Ai\Agents\CyberSecurityAgent;
use App\Http\Middleware\VerifyChatbotCsrf;
use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Models\DashboardSetting;
use App\Models\KnowledgeEntry;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Pengujian PB002 task 19: endpoint POST /api/chatbot/messages
 * dan pencatatan percakapan ke tabel chat_messages.
 *
 * Sejak PB003 setiap POST wajib membawa pasangan cookie chatbot_csrf dan
 * header X-CSRF-TOKEN yang sama.
 */
class ChatbotMessagesTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        // Bersihkan data chatbot dalam transaksi agar hitungan tidak terpengaruh data lokal.
        ChatMessage::query()->delete();
        ChatSession::query()->delete();
        KnowledgeEntry::query()->delete();
        DashboardSetting::where('key', 'chatbot_enabled')->delete();

        // PB004.1: jangan pernah memanggil Gemini sungguhan dari test.
        CyberSecurityAgent::fake(fn (string $prompt) => 'Jawaban AI untuk: '.$prompt);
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

    // Helper: kirim POST dengan cookie + header CSRF yang benar.
    private function postMessages(array $session, array $payload)
    {
        // withCredentials() wajib agar cookie ikut terkirim pada request JSON.
        return $this->withCredentials()
            ->withUnencryptedCookie(VerifyChatbotCsrf::COOKIE, $session['csrf'])
            ->withHeader(VerifyChatbotCsrf::HEADER, $session['csrf'])
            ->postJson('/api/chatbot/messages', $payload);
    }

    // Helper: kirim pesan biasa memakai sesi yang sudah dibuat.
    private function sendMessage(array $session, string $message)
    {
        return $this->postMessages($session, [
            'session_token' => $session['token'],
            'message' => $message,
        ]);
    }

    public function test_pesan_tersimpan_lengkap_dengan_metadata(): void
    {
        $session = $this->initSession();

        $response = $this->sendMessage($session, 'Apa itu phishing?');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.message.role', 'assistant')
            ->assertJsonPath('data.session.question_count', 1);

        // Dua baris log: pertanyaan User dan jawaban bot.
        $this->assertDatabaseCount('chat_messages', 2);

        $assistant = ChatMessage::where('role', 'assistant')->firstOrFail();
        $this->assertSame('knowledge', $assistant->intent);
        $this->assertIsInt($assistant->response_time_ms);
        $this->assertGreaterThanOrEqual(0, $assistant->response_time_ms);
        // PB004.1: jawaban berasal dari agent yang di-fake, bukan fallback keyword.
        $this->assertSame('Jawaban AI untuk: Apa itu phishing?', $assistant->content);
        $this->assertFalse($assistant->is_fallback);

        // question_count dan last_activity_at ikut diperbarui.
        $this->assertSame(1, ChatSession::firstOrFail()->question_count);
    }

    public function test_input_tidak_valid_ditolak_422(): void
    {
        $session = $this->initSession();

        // Pesan kosong.
        $this->sendMessage($session, '')->assertStatus(422);

        // Tanpa session_token.
        $this->postMessages($session, ['message' => 'Halo'])->assertStatus(422);

        // Melebihi batas 500 karakter (SDD 3.8).
        $this->sendMessage($session, str_repeat('a', 501))->assertStatus(422);

        // Validasi gagal tidak boleh menulis log apa pun.
        $this->assertDatabaseCount('chat_messages', 0);
    }

    public function test_token_tidak_dikenal_mengembalikan_404(): void
    {
        $session = $this->initSession();

        $this->postMessages($session, [
            'session_token' => str_repeat('a', 64),
            'message' => 'Halo',
        ])->assertStatus(404);

        $this->assertDatabaseCount('chat_messages', 0);
    }

    public function test_pesan_ditolak_503_saat_chatbot_nonaktif(): void
    {
        $session = $this->initSession();

        DashboardSetting::setValue('chatbot_enabled', '0');

        $this->sendMessage($session, 'Apa itu phishing?')->assertStatus(503);

        // Tidak ada pesan yang tercatat saat chatbot nonaktif.
        $this->assertDatabaseCount('chat_messages', 0);
    }

    public function test_pertanyaan_di_luar_topik_ditandai_fallback(): void
    {
        $session = $this->initSession();

        $this->sendMessage($session, 'Tolong buatkan resep nasi goreng')->assertOk();

        $assistant = ChatMessage::where('role', 'assistant')->firstOrFail();
        $this->assertSame('out_of_topic', $assistant->intent);
        $this->assertTrue($assistant->is_fallback);
        $this->assertSame([], $assistant->sources);
    }

    public function test_jawaban_agent_tidak_fallback_dan_tanpa_sumber_palsu(): void
    {
        $session = $this->initSession();

        $this->sendMessage($session, 'Bagaimana cara mengenali phishing?')->assertOk();

        $assistant = ChatMessage::where('role', 'assistant')->firstOrFail();
        $this->assertSame('knowledge', $assistant->intent);
        $this->assertFalse($assistant->is_fallback);
        $this->assertSame([], $assistant->sources);
    }

    public function test_kegagalan_agent_memberi_respons_cadangan_sementara(): void
    {
        CyberSecurityAgent::fake(fn () => throw new \RuntimeException('Gemini tidak tersedia'));

        $session = $this->initSession();

        $this->sendMessage($session, 'Apa itu phishing?')
            ->assertOk()
            ->assertJsonPath('success', true);

        $assistant = ChatMessage::where('role', 'assistant')->firstOrFail();
        $this->assertSame('knowledge', $assistant->intent);
        $this->assertTrue($assistant->is_fallback);
        $this->assertSame(config('chatbot.fallback_message'), $assistant->content);
    }

    public function test_produk_pada_pertanyaan_terdeteksi(): void
    {
        $session = $this->initSession();

        $this->sendMessage($session, 'Apakah ada celah keamanan di WordPress?')->assertOk();

        $assistant = ChatMessage::where('role', 'assistant')->firstOrFail();
        $this->assertSame('vulnerability', $assistant->intent);
        $this->assertSame('WordPress', $assistant->detected_product);
    }

    public function test_jawaban_tidak_membocorkan_hash_token(): void
    {
        $session = $this->initSession();

        $response = $this->sendMessage($session, 'Apa itu malware?');

        // Response hanya memuat data jawaban dan statistik sesi, tanpa token/hash.
        $this->assertArrayNotHasKey('session_token', $response->json('data.message'));
        $this->assertArrayNotHasKey('session_token', $response->json('data.session'));
        $this->assertArrayNotHasKey('csrf_token', $response->json('data.session'));
    }
}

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
use Mockery\MockInterface;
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

        // PB007: retrieval diuji terpisah; di sini cukup kembalikan bahan tetap.
        $this->mockRetrieval([$this->context()]);
    }

    /** Satu bahan RAG yang dipakai mayoritas pengujian alur jawaban. */
    private function context(): array
    {
        return [
            'chunk_id' => 1,
            'knowledge_entry_id' => 1,
            'title' => 'Mengenali Phishing',
            'content' => 'Phishing adalah upaya penipuan untuk mencuri data pribadi.',
            'source_url' => '/artikel/mengenali-phishing',
            'source_type' => 'article',
            'source_id' => 1,
            'score' => 0.91,
        ];
    }

    // Ganti hasil retrieval untuk pengujian tertentu.
    private function mockRetrieval(array $results): void
    {
        $this->mock(RetrievalService::class, function (MockInterface $mock) use ($results) {
            $mock->shouldReceive('retrieve')->andReturn($results);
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
        $this->mockRetrieval([]);
        $session = $this->initSession();

        $this->sendMessage($session, 'Tolong buatkan resep nasi goreng')->assertOk();

        $assistant = ChatMessage::where('role', 'assistant')->firstOrFail();
        $this->assertSame('out_of_topic', $assistant->intent);
        $this->assertTrue($assistant->is_fallback);
        $this->assertSame([], $assistant->sources);
        CyberSecurityAgent::assertNeverPrompted();
    }

    public function test_pertanyaan_tanpa_kata_kunci_tetap_dijawab_bila_bahan_relevan(): void
    {
        // Tidak memuat kata kunci detectIntent(), tetapi retrieval mengembalikan
        // bahan relevan: intent harus dipromosikan menjadi knowledge.
        $session = $this->initSession();

        $this->sendMessage($session, 'Bagaimana ciri-ciri pesan palsu yang berbahaya?')->assertOk();

        $assistant = ChatMessage::where('role', 'assistant')->firstOrFail();
        $this->assertSame('knowledge', $assistant->intent);
        $this->assertFalse($assistant->is_fallback);
        $this->assertEquals([[
            'type' => 'article',
            'id' => 1,
            'title' => 'Mengenali Phishing',
            'url' => '/artikel/mengenali-phishing',
        ]], $assistant->sources);
    }

    public function test_kegagalan_retrieval_pada_pertanyaan_luar_topik_tetap_out_of_topic(): void
    {
        $this->mock(RetrievalService::class, function (MockInterface $mock) {
            $mock->shouldReceive('retrieve')->andThrow(new \RuntimeException('Embedding gagal'));
        });
        $session = $this->initSession();

        $this->sendMessage($session, 'Tolong buatkan resep nasi goreng')->assertOk();

        $assistant = ChatMessage::where('role', 'assistant')->firstOrFail();
        $this->assertSame('out_of_topic', $assistant->intent);
        $this->assertSame(config('chatbot.out_of_topic_message'), $assistant->content);
        CyberSecurityAgent::assertNeverPrompted();
    }

    public function test_jawaban_agent_tidak_fallback_dan_memakai_sumber_retrieval(): void
    {
        $session = $this->initSession();

        $this->sendMessage($session, 'Bagaimana cara mengenali phishing?')->assertOk();

        $assistant = ChatMessage::where('role', 'assistant')->firstOrFail();
        $this->assertSame('knowledge', $assistant->intent);
        $this->assertFalse($assistant->is_fallback);
        $this->assertEquals([[
            'type' => 'article',
            'id' => 1,
            'title' => 'Mengenali Phishing',
            'url' => '/artikel/mengenali-phishing',
        ]], $assistant->sources);
    }

    public function test_tanpa_bahan_relevan_menjawab_tidak_tersedia_tanpa_memanggil_ai(): void
    {
        $this->mockRetrieval([]);
        $session = $this->initSession();

        $this->sendMessage($session, 'Apa itu phishing?')->assertOk();

        $assistant = ChatMessage::where('role', 'assistant')->firstOrFail();
        $this->assertSame(config('chatbot.rag.no_context_message'), $assistant->content);
        $this->assertTrue($assistant->is_fallback);
        $this->assertSame([], $assistant->sources);

        CyberSecurityAgent::assertNeverPrompted();
    }

    public function test_kegagalan_retrieval_memberi_respons_cadangan(): void
    {
        $this->mock(RetrievalService::class, function (MockInterface $mock) {
            $mock->shouldReceive('retrieve')->andThrow(new \RuntimeException('Embedding gagal'));
        });
        CyberSecurityAgent::fake(fn () => 'Tidak boleh dipanggil.');

        $session = $this->initSession();

        $this->sendMessage($session, 'Apa itu phishing?')->assertOk();

        $assistant = ChatMessage::where('role', 'assistant')->firstOrFail();
        $this->assertTrue($assistant->is_fallback);
        $this->assertSame(config('chatbot.ai_failure_message'), $assistant->content);
        CyberSecurityAgent::assertNeverPrompted();
    }

    public function test_kegagalan_agent_memberi_respons_cadangan(): void
    {
        CyberSecurityAgent::fake(fn () => throw new \RuntimeException('Gemini tidak tersedia'));

        $session = $this->initSession();

        $this->sendMessage($session, 'Apa itu phishing?')
            ->assertOk()
            ->assertJsonPath('success', true);

        $assistant = ChatMessage::where('role', 'assistant')->firstOrFail();
        $this->assertSame('knowledge', $assistant->intent);
        $this->assertTrue($assistant->is_fallback);
        $this->assertSame(config('chatbot.ai_failure_message'), $assistant->content);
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

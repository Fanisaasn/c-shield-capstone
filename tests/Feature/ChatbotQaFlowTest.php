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
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * QA PB008: pengujian alur tanya-jawab chatbot PB006–PB010 dari sisi API
 * (sudut pandang widget), sesuai skenario black box di
 * docs/qa/PB008-blackbox-chatbot.md.
 *
 * Retrieval di-mock dan Gemini di-fake, sehingga yang diuji adalah kontrak
 * GET /api/chatbot/init dan POST /api/chatbot/messages: jawaban + sumber,
 * riwayat sesi, jawaban di luar topik, fallback, quick reply, dan pesan error.
 */
class ChatbotQaFlowTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        ChatMessage::query()->delete();
        ChatSession::query()->delete();
        KnowledgeEntry::query()->delete();
        DashboardSetting::where('key', 'chatbot_enabled')->delete();

        // Jawaban fake memuat prompt agar tiap giliran bisa dibedakan.
        CyberSecurityAgent::fake(fn (string $prompt) => 'Jawaban untuk: '.$prompt.' [1]');

        $this->mockRetrieval([$this->context()]);
    }

    /* ---------------------------------------------------------------- helper */

    private function context(array $overrides = []): array
    {
        return [
            'chunk_id' => 1,
            'knowledge_entry_id' => 10,
            'title' => 'Mengenali Phishing',
            'content' => 'Phishing adalah upaya penipuan untuk mencuri data pribadi.',
            'source_url' => '/artikel/mengenali-phishing',
            'source_type' => 'article',
            'source_id' => 7,
            'score' => 0.91,
            ...$overrides,
        ];
    }

    private function mockRetrieval(array $results): void
    {
        $this->mock(RetrievalService::class, function (MockInterface $mock) use ($results) {
            $mock->shouldReceive('retrieve')->andReturn($results);
        });
    }

    /** @return array{token: string, csrf: string, response: TestResponse} */
    private function initSession(?string $token = null): array
    {
        $url = '/api/chatbot/init'.($token !== null ? '?session_token='.$token : '');
        $response = $this->getJson($url)->assertOk();

        return [
            'token' => $response->json('data.session_token'),
            'csrf' => $response->json('data.csrf_token'),
            'response' => $response,
        ];
    }

    private function send(array $session, mixed $message): TestResponse
    {
        return $this->withCredentials()
            ->withUnencryptedCookie(VerifyChatbotCsrf::COOKIE, $session['csrf'])
            ->withHeader(VerifyChatbotCsrf::HEADER, $session['csrf'])
            ->postJson('/api/chatbot/messages', [
                'session_token' => $session['token'],
                'message' => $message,
            ]);
    }

    /* ------------------------------------------------- PB006: quick reply */

    public function test_tc01_quick_reply_dari_init_dapat_dikirim_dan_dijawab(): void
    {
        KnowledgeEntry::create([
            'title' => 'Apa itu phishing?',
            'content' => 'Phishing adalah penipuan.',
            'type' => 'faq',
            'is_quick_reply' => true,
        ]);

        $session = $this->initSession();
        $quickReplies = $session['response']->json('data.quick_replies');

        $this->assertCount(1, $quickReplies);
        $this->assertSame('Apa itu phishing?', $quickReplies[0]['label']);
        $this->assertNotEmpty($session['response']->json('data.welcome_message'));

        // Widget mengirim label chip apa adanya sebagai pesan.
        $this->send($session, $quickReplies[0]['label'])
            ->assertOk()
            ->assertJsonPath('data.message.role', 'assistant')
            ->assertJsonPath('data.message.content', 'Jawaban untuk: Apa itu phishing? [1]')
            ->assertJsonPath('data.message.is_fallback', false);
    }

    /* ------------------------------------- PB007/PB008: jawaban + sumber */

    public function test_tc02_jawaban_rag_menyertakan_sumber_rujukan_sebagai_tautan(): void
    {
        $session = $this->initSession();

        $message = $this->send($session, 'Apa itu phishing?')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->json('data.message');

        $this->assertSame('knowledge', $message['intent']);
        $this->assertFalse($message['is_fallback']);
        $this->assertStringContainsString('[1]', $message['content']);
        $this->assertSame([[
            'type' => 'article',
            'id' => 7,
            'title' => 'Mengenali Phishing',
            'url' => '/artikel/mengenali-phishing',
        ]], $message['sources']);
        $this->assertIsInt($message['response_time_ms']);
        $this->assertNotNull($message['created_at']);
    }

    public function test_tc03_bahan_ada_tetapi_model_menjawab_tidak_tersedia(): void
    {
        CyberSecurityAgent::fake(fn () => 'TIDAK_TERSEDIA');

        $session = $this->initSession();

        $this->send($session, 'Apa itu phishing?')
            ->assertOk()
            ->assertJsonPath('data.message.content', e(config('chatbot.rag.no_context_message')))
            ->assertJsonPath('data.message.sources', [])
            ->assertJsonPath('data.message.is_fallback', true);
    }

    /* --------------------------------------- PB009: di luar topik / fallback */

    public function test_tc04_pertanyaan_di_luar_topik_tidak_memanggil_ai(): void
    {
        $this->mockRetrieval([]);
        $session = $this->initSession();

        $this->send($session, 'Resep nasi goreng yang enak?')
            ->assertOk()
            ->assertJsonPath('data.message.intent', 'out_of_topic')
            ->assertJsonPath('data.message.content', e(config('chatbot.out_of_topic_message')))
            ->assertJsonPath('data.message.sources', [])
            ->assertJsonPath('data.message.is_fallback', true);

        CyberSecurityAgent::assertNeverPrompted();
    }

    public function test_tc05_topik_keamanan_tanpa_bahan_menjawab_tidak_tersedia(): void
    {
        $this->mockRetrieval([]);
        $session = $this->initSession();

        $this->send($session, 'Bagaimana cara kerja ransomware terbaru?')
            ->assertOk()
            ->assertJsonPath('data.message.intent', 'knowledge')
            ->assertJsonPath('data.message.content', e(config('chatbot.rag.no_context_message')))
            ->assertJsonPath('data.message.is_fallback', true);

        CyberSecurityAgent::assertNeverPrompted();
    }

    public function test_tc06_ai_gagal_tetap_menjawab_dengan_pesan_cadangan(): void
    {
        CyberSecurityAgent::fake(fn () => throw new \RuntimeException('Gemini down'));
        $session = $this->initSession();

        $this->send($session, 'Apa itu phishing?')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.message.content', e(config('chatbot.ai_failure_message')))
            ->assertJsonPath('data.message.is_fallback', true);

        // Pertanyaan User tetap tercatat walau AI gagal.
        $this->assertDatabaseHas('chat_messages', ['role' => 'user', 'content' => 'Apa itu phishing?']);
    }

    /* ------------------------------------------- PB008: riwayat per sesi */

    public function test_tc07_pertanyaan_lanjutan_membawa_riwayat_sesi_ke_model(): void
    {
        $session = $this->initSession();

        $this->send($session, 'Apa itu phishing?')->assertOk();
        $this->send($session, 'Bagaimana cara mencegahnya?')
            ->assertOk()
            ->assertJsonPath('data.session.question_count', 2);

        // Giliran kedua: prompt = pertanyaan terbaru, riwayat = giliran pertama.
        CyberSecurityAgent::assertPrompted(function ($prompt) {
            $history = collect($prompt->agent->messages());

            return $prompt->prompt === 'Bagaimana cara mencegahnya?'
                && $history->count() === 2
                && $history[0]->role->value === 'user'
                && $history[0]->content === 'Apa itu phishing?'
                && $history[1]->role->value === 'assistant'
                && $history[1]->content === 'Jawaban untuk: Apa itu phishing? [1]';
        });
    }

    public function test_tc08_riwayat_utuh_dan_berurutan_saat_widget_dimuat_ulang(): void
    {
        $session = $this->initSession();
        $this->send($session, 'Apa itu phishing?')->assertOk();
        $this->send($session, 'Bagaimana cara mencegahnya?')->assertOk();

        $reload = $this->initSession($session['token']);
        $history = $reload['response']->json('data.history');

        $this->assertSame($session['token'], $reload['token']);
        $this->assertSame(['user', 'assistant', 'user', 'assistant'], array_column($history, 'role'));
        $this->assertSame('Apa itu phishing?', $history[0]['content']);
        $this->assertSame('Bagaimana cara mencegahnya?', $history[2]['content']);
        // Sumber rujukan ikut tersimpan pada riwayat.
        $this->assertSame('/artikel/mengenali-phishing', $history[1]['sources'][0]['url']);
    }

    public function test_tc09_riwayat_tidak_tercampur_antar_sesi(): void
    {
        $sessionA = $this->initSession();
        $this->send($sessionA, 'Apa itu phishing?')->assertOk();

        $sessionB = $this->initSession();
        $this->assertNotSame($sessionA['token'], $sessionB['token']);
        $this->assertSame([], $sessionB['response']->json('data.history'));

        $this->send($sessionB, 'Apa itu malware?')->assertOk();

        // Model untuk sesi B tidak menerima riwayat sesi A.
        CyberSecurityAgent::assertPrompted(fn ($prompt) => $prompt->prompt === 'Apa itu malware?'
            && collect($prompt->agent->messages())->isEmpty());
    }

    public function test_tc10_sesi_berakhir_404_lalu_init_memulai_sesi_baru_tanpa_riwayat(): void
    {
        $session = $this->initSession();
        $this->send($session, 'Apa itu phishing?')->assertOk();

        // Sesi dihapus di server (mis. retensi data).
        ChatSession::query()->delete();

        $this->send($session, 'Bagaimana cara mencegahnya?')
            ->assertNotFound()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Sesi chatbot tidak ditemukan atau sudah berakhir.');

        // Widget lalu memanggil init; token lama tidak dikenal => sesi baru.
        $fresh = $this->initSession($session['token']);

        $this->assertNotSame($session['token'], $fresh['token']);
        $this->assertSame([], $fresh['response']->json('data.history'));
    }

    /* ---------------------------------- PB008: penanganan status error */

    public static function pesanTidakValid(): array
    {
        return [
            'kosong' => ['', 'Pesan tidak boleh kosong.'],
            'hanya spasi' => ['     ', 'Pesan tidak boleh kosong.'],
            'hanya tag HTML' => ['<b></b><script>alert(1)</script>', 'Pesan tidak boleh kosong.'],
            '501 karakter' => [str_repeat('a', 501), 'Pesan maksimal 500 karakter.'],
            'bukan teks' => [['array'], 'Pesan harus berupa teks.'],
        ];
    }

    #[DataProvider('pesanTidakValid')]
    public function test_tc11_pesan_tidak_valid_ditolak_422_dengan_pesan_ramah(mixed $message, string $expected): void
    {
        $session = $this->initSession();

        $this->send($session, $message)
            ->assertStatus(422)
            ->assertJsonPath('errors.message.0', $expected);

        $this->assertDatabaseCount('chat_messages', 0);
    }

    public static function pesanBatasValid(): array
    {
        return [
            '1 karakter' => ['?'],
            '500 karakter' => [str_repeat('a', 500)],
            '500 emoji (multibyte)' => [str_repeat('🔐', 500)],
        ];
    }

    #[DataProvider('pesanBatasValid')]
    public function test_tc12_pesan_pada_batas_panjang_diterima(string $message): void
    {
        $session = $this->initSession();

        $this->send($session, $message)->assertOk();
    }

    public function test_tc13_chatbot_dinonaktifkan_admin_ditolak_503(): void
    {
        $session = $this->initSession();
        DashboardSetting::setValue('chatbot_enabled', '0');

        $this->send($session, 'Apa itu phishing?')
            ->assertStatus(503)
            ->assertJsonPath('message', 'Chatbot sedang tidak aktif.');
    }

    /* ------------------------------------------------- keamanan keluaran */

    public function test_tc14_jawaban_dan_sumber_di_escape_serta_url_berbahaya_dibuang(): void
    {
        CyberSecurityAgent::fake(fn () => '<img src=x onerror=alert(1)> Jawaban');
        $this->mockRetrieval([$this->context([
            'title' => '<b>Judul</b>',
            'source_url' => 'javascript:alert(1)',
        ])]);

        $session = $this->initSession();
        $message = $this->send($session, 'Apa itu phishing?')->assertOk()->json('data.message');

        $this->assertStringNotContainsString('<img', $message['content']);
        $this->assertStringContainsString('&lt;img', $message['content']);
        $this->assertSame('&lt;b&gt;Judul&lt;/b&gt;', $message['sources'][0]['title']);
        $this->assertNull($message['sources'][0]['url']);
    }

    /* ------------------------------------------------------- PB010: rating */

    public function test_tc15_rating_jawaban_helpful_not_helpful(): void
    {
        // Kolom rating/rated_at sudah ada di chat_messages, tetapi belum ada
        // endpoint untuk mengirim rating; tombol di widget hanya tampilan
        // (resources/js/chatbot.js, addBotMessage). Lengkapi saat endpoint dibuat.
        $this->markTestIncomplete('Endpoint rating belum tersedia (PB010).');
    }
}

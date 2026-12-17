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
 * Pengujian PB002 task 18: endpoint GET /api/chatbot/init.
 * Memakai DatabaseTransactions agar data uji selalu di-rollback.
 */
class ChatbotInitTest extends TestCase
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

        // PB004.1: endpoint messages memakai agent Gemini; fake agar test offline.
        CyberSecurityAgent::fake(fn (string $prompt) => 'Jawaban AI untuk: '.$prompt);
    }

    public function test_init_membuat_sesi_anonim_dengan_token_ter_hash(): void
    {
        $response = $this->getJson('/api/chatbot/init');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'data' => ['session_token', 'csrf_token', 'welcome_message', 'quick_replies', 'history'],
            ]);

        $token = $response->json('data.session_token');

        // Token CSRF dikirim dua kali: di payload JSON dan di cookie double-submit.
        $csrfToken = $response->json('data.csrf_token');
        $this->assertSame($csrfToken, $response->getCookie(VerifyChatbotCsrf::COOKIE, false)->getValue());

        // Token asli harus 64 karakter hex dan berbeda dari nilai yang disimpan.
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token);
        $this->assertDatabaseCount('chat_sessions', 1);

        $session = ChatSession::firstOrFail();
        $this->assertSame(hash('sha256', $token), $session->session_token);

        // Token asli tidak boleh tersimpan di database.
        $this->assertDatabaseMissing('chat_sessions', ['session_token' => $token]);
    }

    public function test_init_mengembalikan_503_saat_chatbot_nonaktif(): void
    {
        DashboardSetting::setValue('chatbot_enabled', '0');

        $this->getJson('/api/chatbot/init')
            ->assertStatus(503)
            ->assertJsonPath('success', false);

        // Tidak boleh ada sesi baru saat chatbot nonaktif.
        $this->assertDatabaseCount('chat_sessions', 0);
    }

    public function test_init_melanjutkan_sesi_lama_beserta_riwayat(): void
    {
        $init = $this->getJson('/api/chatbot/init');
        $token = $init->json('data.session_token');

        // Buat satu percakapan agar riwayat tidak kosong.
        // Sejak PB003, POST wajib membawa cookie + header CSRF yang cocok.
        // withCredentials() diperlukan agar cookie ikut terkirim pada request JSON.
        $this->withCredentials()
            ->withUnencryptedCookie(VerifyChatbotCsrf::COOKIE, $init->json('data.csrf_token'))
            ->withHeader(VerifyChatbotCsrf::HEADER, $init->json('data.csrf_token'))
            ->postJson('/api/chatbot/messages', [
                'session_token' => $token,
                'message' => 'Apa itu phishing?',
            ])->assertOk();

        $response = $this->getJson('/api/chatbot/init?session_token='.$token);
        $response->assertOk();

        $this->assertSame($token, $response->json('data.session_token'));
        $this->assertCount(2, $response->json('data.history'));

        // Sesi lama dipakai kembali, bukan dibuat ulang.
        $this->assertDatabaseCount('chat_sessions', 1);
    }

    public function test_init_hanya_mengirim_quick_reply_aktif_dan_berurutan(): void
    {
        KnowledgeEntry::create(['title' => 'Kedua', 'content' => 'Isi', 'type' => 'faq', 'is_quick_reply' => true, 'sort_order' => 2]);
        KnowledgeEntry::create(['title' => 'Pertama', 'content' => 'Isi', 'type' => 'faq', 'is_quick_reply' => true, 'sort_order' => 1]);
        KnowledgeEntry::create(['title' => 'Nonaktif', 'content' => 'Isi', 'type' => 'faq', 'is_quick_reply' => true, 'is_active' => false]);
        KnowledgeEntry::create(['title' => 'Bukan Quick Reply', 'content' => 'Isi', 'type' => 'faq']);

        $labels = collect($this->getJson('/api/chatbot/init')->json('data.quick_replies'))
            ->pluck('label')
            ->all();

        $this->assertSame(['Pertama', 'Kedua'], $labels);
    }

    // PB009: tombol quick reply hanya berasal dari FAQ, bukan konten artikel/materi.
    public function test_init_hanya_mengirim_quick_reply_dari_faq(): void
    {
        KnowledgeEntry::create(['title' => 'Apa itu phishing?', 'content' => 'Isi', 'type' => 'faq', 'is_quick_reply' => true]);
        KnowledgeEntry::create(['title' => 'Artikel Phishing', 'content' => 'Isi', 'type' => 'content', 'is_quick_reply' => true]);

        $replies = $this->getJson('/api/chatbot/init')->json('data.quick_replies');

        $this->assertSame(['Apa itu phishing?'], array_column($replies, 'label'));
        $this->assertSame(['id', 'label'], array_keys($replies[0]));
    }

    public function test_init_membatasi_jumlah_quick_reply(): void
    {
        config(['chatbot.quick_reply_limit' => 2]);

        foreach (range(1, 4) as $i) {
            KnowledgeEntry::create(['title' => "FAQ {$i}", 'content' => 'Isi', 'type' => 'faq', 'is_quick_reply' => true, 'sort_order' => $i]);
        }

        $labels = array_column($this->getJson('/api/chatbot/init')->json('data.quick_replies'), 'label');

        $this->assertSame(['FAQ 1', 'FAQ 2'], $labels);
    }

    // Label di-escape oleh MessageGuard sebelum dikirim ke widget.
    public function test_init_meng_escape_label_quick_reply(): void
    {
        KnowledgeEntry::create(['title' => '<b>Apa itu XSS?</b>', 'content' => 'Isi', 'type' => 'faq', 'is_quick_reply' => true]);

        $label = $this->getJson('/api/chatbot/init')->json('data.quick_replies.0.label');

        $this->assertStringNotContainsString('<b>', $label);
    }

    // PB009: tombol quick reply mengirim labelnya sebagai pertanyaan biasa.
    public function test_label_quick_reply_bisa_dikirim_sebagai_pesan(): void
    {
        KnowledgeEntry::create(['title' => 'Apa itu phishing?', 'content' => 'Isi', 'type' => 'faq', 'is_quick_reply' => true]);

        $init = $this->getJson('/api/chatbot/init');
        $label = $init->json('data.quick_replies.0.label');

        $this->withCredentials()
            ->withUnencryptedCookie(VerifyChatbotCsrf::COOKIE, $init->json('data.csrf_token'))
            ->withHeader(VerifyChatbotCsrf::HEADER, $init->json('data.csrf_token'))
            ->postJson('/api/chatbot/messages', [
                'session_token' => $init->json('data.session_token'),
                'message' => $label,
            ])->assertOk();

        $this->assertDatabaseHas('chat_messages', ['role' => 'user', 'content' => 'Apa itu phishing?']);
    }
}

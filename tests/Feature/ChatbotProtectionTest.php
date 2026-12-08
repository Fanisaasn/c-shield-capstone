<?php

namespace Tests\Feature;

use App\Ai\Agents\CyberSecurityAgent;
use App\Http\Middleware\VerifyChatbotCsrf;
use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Models\DashboardSetting;
use App\Models\KnowledgeEntry;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Pengujian PB003 (task Chaerul): throttle per sesi, respons 429,
 * dan validasi token CSRF double-submit pada endpoint chatbot.
 */
class ChatbotProtectionTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        // Pastikan hitungan rate limiter tidak terbawa dari test lain.
        Cache::flush();

        // Bersihkan data chatbot dalam transaksi agar hitungan tidak terpengaruh data lokal.
        ChatMessage::query()->delete();
        ChatSession::query()->delete();
        KnowledgeEntry::query()->delete();
        DashboardSetting::where('key', 'chatbot_enabled')->delete();

        // PB004.1: endpoint messages memakai agent Gemini; fake agar test offline.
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

    // Helper: POST /messages dengan cookie + header CSRF yang benar.
    private function sendMessage(array $session, string $message)
    {
        return $this->withCredentials()
            ->withUnencryptedCookie(VerifyChatbotCsrf::COOKIE, $session['csrf'])
            ->withHeader(VerifyChatbotCsrf::HEADER, $session['csrf'])
            ->postJson('/api/chatbot/messages', [
                'session_token' => $session['token'],
                'message' => $message,
            ]);
    }

    public function test_post_tanpa_csrf_ditolak_419(): void
    {
        $session = $this->initSession();

        // Tidak mengirim cookie maupun header CSRF.
        $this->postJson('/api/chatbot/messages', [
            'session_token' => $session['token'],
            'message' => 'Halo',
        ])->assertStatus(419)
            ->assertJsonPath('success', false);

        // Request yang ditolak tidak boleh tercatat sebagai pesan.
        $this->assertDatabaseCount('chat_messages', 0);
    }

    public function test_post_dengan_csrf_tidak_cocok_ditolak_419(): void
    {
        $session = $this->initSession();

        // Cookie dan header sengaja berbeda.
        $this->withUnencryptedCookie(VerifyChatbotCsrf::COOKIE, 'nilai-cookie')
            ->withHeader(VerifyChatbotCsrf::HEADER, 'nilai-header')
            ->postJson('/api/chatbot/messages', [
                'session_token' => $session['token'],
                'message' => 'Halo',
            ])->assertStatus(419);
    }

    public function test_post_dengan_csrf_cocok_diterima(): void
    {
        $session = $this->initSession();

        $this->sendMessage($session, 'Apa itu phishing?')->assertOk();
    }

    public function test_batas_30_pesan_per_sesi_lalu_429_dengan_pesan(): void
    {
        $session = $this->initSession();

        // 30 permintaan pertama masih dalam batas.
        for ($i = 1; $i <= 30; $i++) {
            $this->sendMessage($session, "Pertanyaan ke-{$i}")->assertOk();
        }

        // Permintaan ke-31 harus ditolak 429 beserta pesan & retry_after.
        $response = $this->sendMessage($session, 'Pertanyaan ke-31');

        $response->assertStatus(429)
            ->assertJsonPath('success', false)
            ->assertJsonStructure(['success', 'message', 'retry_after'])
            ->assertHeader('Retry-After');

        $this->assertStringContainsString('Terlalu banyak permintaan', $response->json('message'));
        $this->assertGreaterThan(0, $response->json('retry_after'));
    }

    public function test_sesi_lain_tidak_ikut_terblokir(): void
    {
        $sessionA = $this->initSession();

        // Habiskan kuota sesi A.
        for ($i = 1; $i <= 30; $i++) {
            $this->sendMessage($sessionA, "A-{$i}")->assertOk();
        }
        $this->sendMessage($sessionA, 'A-31')->assertStatus(429);

        // Sesi B tetap bisa mengirim pesan karena limit dihitung per token sesi.
        $sessionB = $this->initSession();
        $this->sendMessage($sessionB, 'Halo dari sesi B')->assertOk();
    }

    public function test_init_dibatasi_20_per_menit_per_ip(): void
    {
        // 20 permintaan pertama masih boleh.
        for ($i = 1; $i <= 20; $i++) {
            $this->getJson('/api/chatbot/init')->assertOk();
        }

        // Permintaan ke-21 ditolak 429 dengan format JSON yang sama.
        $this->getJson('/api/chatbot/init')
            ->assertStatus(429)
            ->assertJsonPath('success', false)
            ->assertJsonStructure(['success', 'message', 'retry_after'])
            ->assertHeader('Retry-After');
    }
}

<?php

namespace Tests\Feature;

use App\Ai\Agents\CyberSecurityAgent;
use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Services\ChatbotAiResponder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Pengujian PB004.1: integrasi Laravel AI SDK, konfigurasi Gemini,
 * dan pengiriman riwayat sesi sebagai konteks agent.
 */
class ChatbotAiTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        ChatMessage::query()->delete();
        ChatSession::query()->delete();
    }

    public function test_agent_memakai_model_timeout_dan_provider_dari_konfigurasi(): void
    {
        config([
            'chatbot.ai.provider' => 'gemini',
            'chatbot.ai.model' => 'gemini-test-model',
            'chatbot.ai.timeout' => 12,
        ]);

        $agent = new CyberSecurityAgent;

        $this->assertSame('gemini', $agent->provider());
        $this->assertSame('gemini-test-model', $agent->model());
        $this->assertSame(12, $agent->timeout());
    }

    public function test_agent_memetakan_riwayat_menjadi_messages(): void
    {
        $agent = new CyberSecurityAgent([
            ['role' => 'user', 'content' => 'Apa itu phishing?'],
            ['role' => 'assistant', 'content' => 'Phishing adalah upaya menipu korban.'],
            ['role' => 'tool_result', 'content' => 'Diabaikan.'],
            ['role' => 'user', 'content' => '   '],
        ]);

        $messages = collect($agent->messages());

        $this->assertCount(2, $messages);
        $this->assertSame('user', $messages[0]->role->value);
        $this->assertSame('Apa itu phishing?', $messages[0]->content);
        $this->assertSame('assistant', $messages[1]->role->value);
    }

    public function test_responder_mengirim_pesan_terbaru_dan_riwayat_tanpa_duplikasi(): void
    {
        $session = ChatSession::create([
            'session_token' => hash('sha256', 'token-test'),
            'started_at' => now(),
            'last_activity_at' => now(),
        ]);

        $session->messages()->create(['role' => 'user', 'content' => 'Apa itu phishing?']);
        $session->messages()->create(['role' => 'assistant', 'content' => 'Phishing adalah upaya menipu korban.']);
        $current = $session->messages()->create(['role' => 'user', 'content' => 'Bagaimana mencegahnya?']);

        CyberSecurityAgent::fake(fn (string $prompt) => 'Jawaban: '.$prompt);

        $answer = app(ChatbotAiResponder::class)->answer($session, $current->content, $current->id);

        $this->assertSame('Jawaban: Bagaimana mencegahnya?', $answer['content']);
        $this->assertSame([], $answer['sources']);
        $this->assertFalse($answer['is_fallback']);

        // Prompt yang diterima hanya pertanyaan terbaru, sedangkan riwayat
        // sebelumnya tersedia di agent sebagai konteks.
        CyberSecurityAgent::assertPrompted(function ($prompt) {
            $history = collect($prompt->agent->messages());

            return $prompt->prompt === 'Bagaimana mencegahnya?'
                && $history->count() === 2
                && $history[0]->content === 'Apa itu phishing?'
                && $history[1]->role->value === 'assistant';
        });
    }

    public function test_agent_menyisipkan_bahan_rujukan_dan_aturan_sitasi(): void
    {
        $context = [
            [
                'title' => 'Mengenali Phishing',
                'content' => 'Phishing adalah upaya penipuan untuk mencuri data pribadi.',
                'source_url' => '/artikel/mengenali-phishing',
            ],
        ];

        $instructions = (string) (new CyberSecurityAgent([], $context))->instructions();

        $this->assertStringContainsString(config('chatbot.system_prompt'), $instructions);
        $this->assertStringContainsString(config('chatbot.rag.instructions'), $instructions);
        $this->assertStringContainsString('BAHAN RUJUKAN:', $instructions);
        $this->assertStringContainsString('[1] Mengenali Phishing (/artikel/mengenali-phishing)', $instructions);
        $this->assertStringContainsString('Phishing adalah upaya penipuan', $instructions);

        // Tanpa bahan, instruksi tetap seperti PB004.1 (tanpa aturan RAG).
        $this->assertStringNotContainsString(
            'BAHAN RUJUKAN:',
            (string) (new CyberSecurityAgent)->instructions()
        );
    }

    public function test_responder_mengembalikan_sumber_dari_bahan_tanpa_duplikasi(): void
    {
        $session = $this->makeSession();
        CyberSecurityAgent::fake(fn () => 'Phishing adalah penipuan [1].');

        $answer = app(ChatbotAiResponder::class)->answer($session, 'Apa itu phishing?', null, [
            [
                'knowledge_entry_id' => 10,
                'title' => 'Mengenali Phishing',
                'content' => 'Bagian pertama.',
                'source_url' => '/artikel/mengenali-phishing',
                'source_type' => 'article',
                'source_id' => 3,
            ],
            [
                'knowledge_entry_id' => 11,
                'title' => 'Tip Phishing',
                'content' => 'Bagian kedua dari artikel yang sama.',
                'source_url' => '/artikel/mengenali-phishing',
                'source_type' => 'article',
                'source_id' => 3,
            ],
            [
                'knowledge_entry_id' => 12,
                'title' => 'FAQ Kata Sandi',
                'content' => 'Gunakan kata sandi yang kuat.',
                'source_url' => null,
                'source_type' => 'manual',
                'source_id' => null,
            ],
        ]);

        $this->assertSame('Phishing adalah penipuan [1].', $answer['content']);
        $this->assertFalse($answer['is_fallback']);
        $this->assertSame([
            ['type' => 'article', 'id' => 3, 'title' => 'Mengenali Phishing', 'url' => '/artikel/mengenali-phishing'],
            ['type' => 'knowledge_entry', 'id' => 12, 'title' => 'FAQ Kata Sandi', 'url' => null],
        ], $answer['sources']);
    }

    public function test_responder_mengganti_penanda_tidak_tersedia_dengan_pesan_baku(): void
    {
        $session = $this->makeSession();
        CyberSecurityAgent::fake(fn () => 'TIDAK_TERSEDIA');

        $answer = app(ChatbotAiResponder::class)->answer($session, 'Apa itu phishing?', null, [
            [
                'knowledge_entry_id' => 10,
                'title' => 'Mengenali Phishing',
                'content' => 'Bahan yang tidak memuat jawaban.',
                'source_url' => '/artikel/mengenali-phishing',
                'source_type' => 'article',
                'source_id' => 3,
            ],
        ]);

        $this->assertSame(config('chatbot.rag.no_context_message'), $answer['content']);
        $this->assertSame([], $answer['sources']);
        $this->assertTrue($answer['is_fallback']);
    }

    private function makeSession(): ChatSession
    {
        return ChatSession::create([
            'session_token' => hash('sha256', 'token-'.uniqid()),
            'started_at' => now(),
            'last_activity_at' => now(),
        ]);
    }
}

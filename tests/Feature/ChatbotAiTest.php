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

        $this->assertSame('Jawaban: Bagaimana mencegahnya?', $answer);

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
}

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
 * UI-05: pertanyaan lanjutan ("bagaimana mencegahnya?") harus membawa topik
 * pertanyaan sebelumnya ke query retrieval RAG, sedangkan pertanyaan topik
 * baru tetap dicari apa adanya.
 */
class ChatbotFollowUpTest extends TestCase
{
    use DatabaseTransactions;

    /** @var list<string> */
    private array $retrievalQueries = [];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        ChatMessage::query()->delete();
        ChatSession::query()->delete();
        KnowledgeEntry::query()->delete();
        DashboardSetting::where('key', 'chatbot_enabled')->delete();

        CyberSecurityAgent::fake(fn (string $prompt) => 'Jawaban AI untuk: '.$prompt.' [1]');

        $this->retrievalQueries = [];
        $this->mock(RetrievalService::class, function (MockInterface $mock) {
            $mock->shouldReceive('retrieve')
                ->andReturnUsing(function (string $question) {
                    $this->retrievalQueries[] = $question;

                    return [[
                        'chunk_id' => 1,
                        'knowledge_entry_id' => 1,
                        'title' => 'Mengenali Phishing',
                        'content' => 'Phishing adalah upaya penipuan untuk mencuri data pribadi.',
                        'source_url' => '/artikel/mengenali-phishing',
                        'source_type' => 'article',
                        'source_id' => 1,
                        'score' => 0.91,
                    ]];
                });
        });
    }

    /** @return array{token: string, csrf: string} */
    private function initSession(): array
    {
        $response = $this->getJson('/api/chatbot/init')->assertOk();

        return [
            'token' => $response->json('data.session_token'),
            'csrf' => $response->json('data.csrf_token'),
        ];
    }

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

    public function test_pertanyaan_lanjutan_membawa_topik_pertanyaan_sebelumnya_ke_retrieval(): void
    {
        $session = $this->initSession();

        $this->sendMessage($session, 'Apa itu phishing?')->assertOk();
        $this->sendMessage($session, 'Bagaimana cara mencegahnya?')->assertOk();

        $this->assertCount(2, $this->retrievalQueries);
        $this->assertSame('Apa itu phishing?', $this->retrievalQueries[0]);
        $this->assertStringContainsString('Apa itu phishing?', $this->retrievalQueries[1]);
        $this->assertStringContainsString('Bagaimana cara mencegahnya?', $this->retrievalQueries[1]);
    }

    public function test_pertanyaan_topik_baru_tidak_digabung_dengan_topik_sebelumnya(): void
    {
        $session = $this->initSession();

        $this->sendMessage($session, 'Apa itu phishing?')->assertOk();
        $this->sendMessage($session, 'Apa itu ransomware?')->assertOk();

        $this->assertCount(2, $this->retrievalQueries);
        $this->assertSame('Apa itu ransomware?', $this->retrievalQueries[1]);
    }

    public function test_pertanyaan_lanjutan_tanpa_riwayat_tetap_memakai_pesan_asli(): void
    {
        $session = $this->initSession();

        $this->sendMessage($session, 'Bagaimana cara mencegahnya?')->assertOk();

        $this->assertSame(['Bagaimana cara mencegahnya?'], $this->retrievalQueries);
    }

    public function test_rantai_pertanyaan_lanjutan_mempertahankan_topik_awal(): void
    {
        $session = $this->initSession();

        $this->sendMessage($session, 'Apa itu phishing?')->assertOk();
        $this->sendMessage($session, 'Apa saja cirinya?')->assertOk();
        $this->sendMessage($session, 'Bagaimana mencegahnya?')->assertOk();

        $this->assertCount(3, $this->retrievalQueries);
        $this->assertStringContainsString('Apa itu phishing?', $this->retrievalQueries[2]);
        $this->assertStringContainsString('Apa saja cirinya?', $this->retrievalQueries[2]);
        $this->assertStringContainsString('Bagaimana mencegahnya?', $this->retrievalQueries[2]);
    }

    public function test_pertanyaan_lengkap_dengan_topik_tidak_digabung(): void
    {
        $session = $this->initSession();

        $this->sendMessage($session, 'Apa itu phishing?')->assertOk();
        $this->sendMessage($session, 'Bagaimana cara mencegah phishing?')->assertOk();

        $this->assertCount(2, $this->retrievalQueries);
        $this->assertSame('Bagaimana cara mencegah phishing?', $this->retrievalQueries[1]);
    }

    public function test_ucapan_singkat_bukan_pertanyaan_tidak_digabung(): void
    {
        $session = $this->initSession();

        $this->sendMessage($session, 'Apa itu phishing?')->assertOk();
        $this->sendMessage($session, 'Terima kasih')->assertOk();

        $this->assertCount(2, $this->retrievalQueries);
        $this->assertSame('Terima kasih', $this->retrievalQueries[1]);
    }
}

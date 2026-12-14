<?php

namespace Tests\Feature;

use App\Ai\Agents\CyberSecurityAgent;
use App\Http\Middleware\VerifyChatbotCsrf;
use App\Models\Article;
use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Models\DashboardSetting;
use App\Models\KnowledgeEntry;
use App\Services\ChatbotFallbackResponder;
use App\Services\RetrievalService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Pengujian PB004.3: fallback saat AI gagal.
 *
 * Mencakup error biasa, timeout, kuota habis, serta tampilnya tautan
 * artikel/FAQ terkait pada jawaban cadangan.
 */
class ChatbotFallbackTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        ChatMessage::query()->delete();
        ChatSession::query()->delete();
        KnowledgeEntry::query()->delete();
        DashboardSetting::where('key', 'chatbot_enabled')->delete();

        // PB007: retrieval selalu menyediakan bahan agar pengujian mencapai
        // pemanggilan AI (yang kemudian gagal dan memicu fallback).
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

    // Helper: kirim POST dengan cookie + header CSRF yang benar.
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

    // Helper: artikel terbit sederhana.
    private function article(string $title, string $content): Article
    {
        return Article::create([
            'title' => $title,
            'slug' => Str::slug($title).'-'.Str::lower(Str::random(6)),
            'excerpt' => Str::limit($content, 120),
            'content' => $content,
            'is_published' => true,
            'published_at' => now(),
        ]);
    }

    public function test_error_ai_menampilkan_jawaban_cadangan_dan_tautan_artikel(): void
    {
        $article = $this->article(
            'Mengenali Phishing',
            'Phishing adalah upaya penipuan untuk mencuri data pribadi melalui pesan palsu.'
        );

        CyberSecurityAgent::fake(fn () => throw new \RuntimeException('AI sedang down'));

        $session = $this->initSession();
        $this->sendMessage($session, 'Apa itu phishing?')
            ->assertOk()
            ->assertJsonPath('success', true);

        $assistant = ChatMessage::where('role', 'assistant')->firstOrFail();
        $this->assertSame('knowledge', $assistant->intent);
        $this->assertTrue($assistant->is_fallback);
        $this->assertSame(config('chatbot.ai_failure_message'), $assistant->content);

        $articleSource = collect($assistant->sources)->firstWhere('type', 'article');
        $this->assertNotNull($articleSource);
        $this->assertSame($article->id, $articleSource['id']);
        $this->assertSame($article->title, $articleSource['title']);
        $this->assertStringContainsString('/artikel/', (string) $articleSource['url']);
    }

    public function test_faq_terkait_disertakan_pada_jawaban_cadangan(): void
    {
        $faq = KnowledgeEntry::create([
            'title' => 'Apa itu ransomware?',
            'content' => 'Ransomware adalah malware yang mengunci data korban.',
            'type' => 'faq',
            'is_active' => true,
            'source_url' => 'https://example.test/faq/ransomware',
        ]);

        CyberSecurityAgent::fake(fn () => throw new \RuntimeException('AI sedang down'));

        $session = $this->initSession();
        $this->sendMessage($session, 'Apa itu ransomware?')->assertOk();

        $assistant = ChatMessage::where('role', 'assistant')->firstOrFail();
        $this->assertTrue($assistant->is_fallback);

        $faqSource = collect($assistant->sources)->firstWhere('type', 'faq');
        $this->assertNotNull($faqSource);
        $this->assertSame($faq->id, $faqSource['id']);
        $this->assertSame('https://example.test/faq/ransomware', $faqSource['url']);
    }

    public function test_timeout_agent_tetap_menghasilkan_jawaban_cadangan(): void
    {
        CyberSecurityAgent::fake(
            fn () => throw ProviderConnectionException::forProvider('gemini', 28)
        );

        $session = $this->initSession();
        $this->sendMessage($session, 'Apa itu malware?')->assertOk();

        $assistant = ChatMessage::where('role', 'assistant')->firstOrFail();
        $this->assertTrue($assistant->is_fallback);
        $this->assertSame(config('chatbot.ai_failure_message'), $assistant->content);
    }

    public function test_tanpa_artikel_terkait_tetap_menampilkan_artikel_terbaru(): void
    {
        Article::query()->delete();

        $latest = $this->article(
            'Panduan Kata Sandi Kuat',
            'Gunakan kata sandi panjang dan unik untuk setiap akun.'
        );

        CyberSecurityAgent::fake(fn () => throw new \RuntimeException('AI sedang down'));

        $session = $this->initSession();
        // Tidak ada kata kunci "malware" pada artikel di atas.
        $this->sendMessage($session, 'Apa itu malware?')->assertOk();

        $assistant = ChatMessage::where('role', 'assistant')->firstOrFail();
        $ids = collect($assistant->sources)->where('type', 'article')->pluck('id');

        $this->assertTrue($ids->contains($latest->id));
    }

    public function test_exception_ai_diklasifikasikan_dengan_benar(): void
    {
        $responder = app(ChatbotFallbackResponder::class);

        $this->assertSame(
            'timeout',
            $responder->reason(ProviderConnectionException::forProvider('gemini', 28))
        );
        $this->assertSame(
            'quota',
            $responder->reason(InsufficientCreditsException::forProvider('gemini', 429))
        );
        $this->assertSame('error', $responder->reason(new \RuntimeException('lainnya')));
    }
}

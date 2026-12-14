<?php

namespace Tests\Feature;

use App\Ai\Agents\CyberSecurityAgent;
use App\Models\Article;
use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeEntry;
use App\Services\ChatbotService;
use App\Services\RetrievalService;
use App\Support\KnowledgeIngestionService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Pengujian alur PB007 dari pengisian knowledge sampai jawaban chatbot.
 *
 * Berbeda dari ChatbotMessagesTest yang mem-mock retrieval, di sini rantai
 * impor artikel -> chunk -> embedding -> retrieval -> prompt benar-benar
 * dijalankan. Hanya Gemini yang di-fake agar tidak memakai kuota/API asli.
 */
class KnowledgeRagFlowTest extends TestCase
{
    use DatabaseTransactions;

    private int $dimensions;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'knowledge.embedding.api_key' => 'test-key',
            'knowledge.embedding.base_url' => 'https://gemini.test/v1beta',
            'knowledge.embedding.model' => 'gemini-embedding-2',
            'chatbot.rag.top_k' => 4,
            'chatbot.rag.min_score' => 0.65,
        ]);

        $this->dimensions = (int) config('knowledge.embedding.dimensions');

        ChatMessage::query()->delete();
        ChatSession::query()->delete();
        KnowledgeChunk::query()->delete();
        KnowledgeEntry::query()->delete();

        Http::preventStrayRequests();
    }

    /**
     * Query dianggap cocok dengan dokumen bila vektornya searah.
     * Vektor dokumen selalu [1, 0, ...]; vektor query diatur per test.
     */
    private function fakeGemini(array $queryComponents = [0.9, 0.1]): void
    {
        Http::fake(['gemini.test/*' => function (Request $request) use ($queryComponents) {
            $text = (string) $request['content']['parts'][0]['text'];
            $components = str_contains($text, 'query:') ? $queryComponents : [1.0, 0.0];

            return Http::response([
                'embedding' => ['values' => array_pad($components, $this->dimensions, 0.0)],
            ]);
        }]);
    }

    private function article(): Article
    {
        return Article::create([
            'title' => 'Mengenali Ciri-Ciri Email dan Pesan Phishing',
            'slug' => 'uji-rag-'.Str::lower(Str::random(8)),
            'excerpt' => 'Ciri-ciri email phishing yang perlu diwaspadai.',
            'content' => 'Phishing adalah upaya penipuan untuk mencuri data pribadi. '
                .'Email palsu biasanya mendesak korban dan meminta kata sandi.',
            'is_published' => true,
            'published_at' => now(),
        ]);
    }

    /** Impor artikel lalu jalankan indexing persis seperti job antrean. */
    private function importIndexedArticle(Article $article): KnowledgeEntry
    {
        Queue::fake();

        $service = app(KnowledgeIngestionService::class);
        $entry = $service->importFrom('article', $article->id);
        $service->ingest($entry->fresh());

        return $entry->fresh();
    }

    private function chatSession(): ChatSession
    {
        return ChatSession::create([
            'session_token' => hash('sha256', 'rag-flow-'.uniqid()),
            'started_at' => now(),
            'last_activity_at' => now(),
        ]);
    }

    public function test_alur_impor_artikel_sampai_jawaban_bersumber(): void
    {
        $this->fakeGemini();
        $article = $this->article();
        $entry = $this->importIndexedArticle($article);

        // 1. Pengisian knowledge berhasil.
        $this->assertSame(KnowledgeEntry::STATUS_INDEXED, $entry->index_status);
        $this->assertSame(1, $entry->chunks()->count());
        $this->assertSame(
            (string) config('knowledge.embedding.model'),
            $entry->chunks()->sole()->embedding_model
        );

        // 2. Retrieval menemukan chunk artikel.
        $context = app(RetrievalService::class)->retrieve('Apa itu phishing?');

        $this->assertCount(1, $context);
        $this->assertSame($entry->id, $context[0]['knowledge_entry_id']);
        $this->assertSame('/artikel/'.$article->slug, $context[0]['source_url']);
        $this->assertGreaterThanOrEqual(0.65, $context[0]['score']);

        // 3. Chatbot menjawab dari bahan dan menyimpan sources[].
        CyberSecurityAgent::fake(fn () => 'Phishing adalah penipuan untuk mencuri data [1].');

        [, $assistant] = app(ChatbotService::class)->handleMessage(
            $this->chatSession(),
            'Apa itu phishing?'
        );

        $this->assertSame('knowledge', $assistant->intent);
        $this->assertFalse($assistant->is_fallback);
        $this->assertStringContainsString('[1]', $assistant->content);
        $this->assertEquals([[
            'type' => 'article',
            'id' => $article->id,
            'title' => $article->title,
            'url' => '/artikel/'.$article->slug,
        ]], $assistant->sources);
    }

    public function test_pertanyaan_tanpa_bahan_tidak_memanggil_model(): void
    {
        // Query ortogonal terhadap dokumen: skor 0 sehingga tidak ada konteks.
        $this->fakeGemini([0.0, 1.0]);
        $this->importIndexedArticle($this->article());

        CyberSecurityAgent::fake(fn () => 'Tidak boleh dipanggil.');

        [, $assistant] = app(ChatbotService::class)->handleMessage(
            $this->chatSession(),
            'Apa itu phishing?'
        );

        $this->assertTrue($assistant->is_fallback);
        $this->assertSame(config('chatbot.rag.no_context_message'), $assistant->content);
        $this->assertSame([], $assistant->sources);
        CyberSecurityAgent::assertNeverPrompted();
    }

    public function test_pertanyaan_tanpa_kata_kunci_dipromosikan_jadi_knowledge(): void
    {
        $this->fakeGemini();
        $this->importIndexedArticle($this->article());

        CyberSecurityAgent::fake(fn () => 'Ciri email palsu adalah mendesak korban [1].');

        [, $assistant] = app(ChatbotService::class)->handleMessage(
            $this->chatSession(),
            'Bagaimana ciri-ciri pesan palsu yang berbahaya?'
        );

        $this->assertSame('knowledge', $assistant->intent);
        $this->assertFalse($assistant->is_fallback);
        $this->assertNotEmpty($assistant->sources);
    }
}

<?php

namespace Tests\Feature;

use App\Exceptions\KnowledgeIndexingException;
use App\Jobs\IndexKnowledgeEntryJob;
use App\Models\Article;
use App\Models\Flyer;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeEntry;
use App\Models\LearningMaterial;
use App\Support\GeminiEmbedder;
use App\Support\KnowledgeIngestionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Tests\TestCase;

class KnowledgeIngestionTest extends TestCase
{
    private const BODY = 'Phishing adalah upaya penipuan yang menyamar sebagai pihak resmi.';

    protected function setUp(): void
    {
        parent::setUp();

        // Always an isolated in-memory database, never the real one from .env.
        config(['database.default' => 'knowledge_test', 'database.connections.knowledge_test' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
        ]]);
        config([
            'knowledge.chunk' => ['size' => 800, 'overlap' => 100],
            'knowledge.min_content_length' => 30,
            'knowledge.embedding' => [
                'api_key' => 'test-key', 'base_url' => 'https://gemini.test/v1beta',
                'model' => 'gemini-embedding-2', 'dimensions' => 3, 'timeout' => 5,
            ],
        ]);
        $this->artisan('migrate');
        $this->createKnowledgeTables();
        Http::preventStrayRequests();
    }

    /**
     * Stand-in for the chatbot migrations (PB001), following SDD 4.2 plus
     * index_status and index_error. Not used once those migrations exist.
     */
    private function createKnowledgeTables(): void
    {
        if (Schema::hasTable('knowledge_entries')) {
            return;
        }

        Schema::create('knowledge_entries', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->longText('content');
            $table->string('type', 10);
            $table->string('source_type', 30);
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('source_url', 500)->nullable();
            $table->boolean('is_quick_reply');
            $table->boolean('is_active');
            $table->integer('sort_order');
            $table->string('index_status', 20)->default('pending');
            $table->text('index_error')->nullable();
            $table->timestamp('indexed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('knowledge_chunks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('knowledge_entry_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('chunk_index');
            $table->text('content');
            $table->unsignedInteger('token_count')->nullable();
            $table->json('embedding');
            $table->string('embedding_model', 100);
            $table->timestamps();
            $table->unique(['knowledge_entry_id', 'chunk_index']);
        });
    }

    private function service(): KnowledgeIngestionService
    {
        return app(KnowledgeIngestionService::class);
    }

    private function fakeGemini(): void
    {
        Http::fake(['gemini.test/*' => Http::response(['embedding' => ['values' => [0.1, 0.2, 0.3]]])]);
    }

    private function article(array $overrides = []): Article
    {
        return Article::create([
            'title' => 'Mengenal Phishing', 'slug' => 'mengenal-phishing', 'content' => '<div>'.self::BODY.'</div>',
            'is_published' => true, 'published_at' => now(), ...$overrides,
        ]);
    }

    /** A saved entry whose indexing job has not run. */
    private function pendingEntry(string $content = self::BODY): KnowledgeEntry
    {
        Queue::fake();

        return $this->service()->save(['title' => 'Phishing', 'content' => $content]);
    }

    public function test_clean_removes_html_and_keeps_line_breaks(): void
    {
        $html = '<style>p{}</style><h1>Judul</h1><div>Satu &amp;&nbsp;<strong>dua</strong><br>tiga</div>'
            .'<ul><li>a</li><li>b</li></ul><script>alert(1)</script>'
            .'<figcaption><span class="attachment__name">foto.png</span> <span class="attachment__size">12 KB</span></figcaption>';

        $this->assertSame("Judul\nSatu & dua\ntiga\na\nb", $this->service()->clean($html));
        $this->assertSame('Tag <script> berbahaya', $this->service()->clean('Tag &lt;script&gt; berbahaya'));
        $this->assertSame('', $this->service()->clean(null));
    }

    public function test_short_text_is_one_chunk_and_empty_text_is_none(): void
    {
        $this->assertSame([self::BODY], $this->service()->chunk(self::BODY));
        $this->assertSame([], $this->service()->chunk("  \n "));
        $this->assertCount(1, $this->service()->chunk(str_repeat('a', 800)));
    }

    public function test_long_text_is_split_at_sentences_with_overlap(): void
    {
        $text = implode(' ', array_map(fn ($i) => "Kalimat nomor {$i} tentang keamanan.", range(1, 100)));
        $chunks = $this->service()->chunk($text);

        $this->assertGreaterThan(4, count($chunks));
        $position = 0;
        foreach ($chunks as $i => $chunk) {
            $this->assertLessThanOrEqual(800, mb_strlen($chunk));
            $this->assertStringEndsWith('.', $chunk);
            $start = mb_strpos($text, $chunk);
            $this->assertNotFalse($start);
            if ($i > 0) {
                $overlap = $position - $start;
                $this->assertGreaterThan(50, $overlap);
                $this->assertLessThanOrEqual(100, $overlap);
            }
            $position = $start + mb_strlen($chunk);
        }
        $this->assertSame(mb_strlen($text), $position);
    }

    public function test_text_without_spaces_and_multibyte_text_is_split_safely(): void
    {
        $chunks = $this->service()->chunk(str_repeat('é', 2000));

        $this->assertSame([800, 800, 600], array_map('mb_strlen', $chunks));
        $this->assertTrue(mb_check_encoding(implode('', $chunks), 'UTF-8'));
    }

    public function test_chunk_size_is_configurable_and_invalid_overlap_is_rejected(): void
    {
        config(['knowledge.chunk' => ['size' => 20, 'overlap' => 5]]);
        $this->assertGreaterThan(1, count($this->service()->chunk(self::BODY)));

        config(['knowledge.chunk' => ['size' => 200, 'overlap' => 100]]);
        $this->expectException(InvalidArgumentException::class);
        $this->service();
    }

    public function test_saving_an_entry_indexes_it(): void
    {
        $this->fakeGemini();

        $entry = $this->service()->save(['title' => 'Phishing', 'content' => '<p>'.self::BODY.'</p>'])->fresh();

        $this->assertSame('indexed', $entry->index_status);
        $this->assertNotNull($entry->indexed_at);
        $chunk = $entry->chunks->sole();
        $this->assertSame(self::BODY, $chunk->content);
        $this->assertSame([0.1, 0.2, 0.3], $chunk->vector());
        $this->assertSame('gemini-embedding-2', $chunk->embedding_model);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://gemini.test/v1beta/models/gemini-embedding-2:embedContent'
            && $request->hasHeader('x-goog-api-key', 'test-key')
            && $request['output_dimensionality'] === 3
            && $request['content']['parts'][0]['text'] === 'title: Phishing | text: '.self::BODY);
    }

    public function test_each_chunk_is_embedded_and_old_chunks_are_replaced(): void
    {
        $this->fakeGemini();
        $entry = $this->service()->save(['title' => 'Panjang', 'content' => str_repeat('Jaga kata sandi Anda. ', 100)]);
        $this->assertGreaterThan(1, KnowledgeChunk::count());
        Http::assertSentCount(KnowledgeChunk::count());

        $this->service()->save(['content' => self::BODY], $entry->fresh());

        $this->assertSame(self::BODY, KnowledgeChunk::sole()->content);
    }

    public function test_only_text_changes_queue_indexing(): void
    {
        $this->fakeGemini();
        $entry = $this->service()->save(['title' => 'Phishing', 'content' => self::BODY])->fresh();
        Queue::fake();

        $this->service()->save(['is_active' => false], $entry);
        Queue::assertNothingPushed();
        $this->assertSame(0, KnowledgeEntry::searchable()->count());

        $this->service()->save(['title' => 'Judul baru', 'is_active' => true], $entry);
        Queue::assertPushed(IndexKnowledgeEntryJob::class, 1);
        $this->assertSame('pending', $entry->fresh()->index_status);
        $this->assertSame(0, KnowledgeEntry::searchable()->count());
    }

    public function test_permanent_error_marks_entry_failed_without_retry(): void
    {
        $entry = $this->pendingEntry();
        Http::fake(['gemini.test/*' => Http::response(['error' => ['message' => 'API key not valid']], 400)]);

        $job = (new IndexKnowledgeEntryJob($entry->id))->withFakeQueueInteractions();
        app()->call([$job, 'handle']);
        $job->assertFailed();
        $job->failed($job->job->failedWith);

        $this->assertSame('failed', $entry->fresh()->index_status);
        $this->assertStringContainsString('API key not valid', $entry->fresh()->index_error);
    }

    public function test_missing_api_key_is_reported(): void
    {
        config(['knowledge.embedding.api_key' => null]);

        $entry = $this->service()->save(['title' => 'Phishing', 'content' => self::BODY])->fresh();

        $this->assertSame('failed', $entry->index_status);
        $this->assertStringContainsString('GEMINI_API_KEY', $entry->index_error);
    }

    public function test_temporary_error_is_retried_on_the_queue_then_marked_failed_and_can_be_reindexed(): void
    {
        config(['queue.default' => 'database', 'queue.connections.database.connection' => null]);
        Http::fake(['gemini.test/*' => Http::sequence()
            ->push(['error' => ['message' => 'quota']], 429)
            ->push([], 503)
            ->push(['error' => ['message' => 'quota']], 429)
            ->push(['embedding' => ['values' => [0.1, 0.2, 0.3]]])]);
        $entry = $this->service()->save(['title' => 'Phishing', 'content' => self::BODY]);

        $this->artisan('queue:work', ['--once' => true, '--sleep' => 0]);
        $this->assertSame('pending', $entry->fresh()->index_status);

        $this->travel(2)->minutes();
        $this->artisan('queue:work', ['--once' => true, '--sleep' => 0]);
        $this->assertSame('pending', $entry->fresh()->index_status);

        $this->travel(10)->minutes();
        $this->artisan('queue:work', ['--once' => true, '--sleep' => 0]);
        $this->assertSame('failed', $entry->fresh()->index_status);
        $this->assertStringContainsString('429', $entry->fresh()->index_error);

        $this->artisan('knowledge:reindex')->assertSuccessful();
        $this->artisan('queue:work', ['--once' => true, '--sleep' => 0]);
        $this->assertSame('indexed', $entry->fresh()->index_status);
        $this->assertNull($entry->fresh()->index_error);
        $this->assertSame(1, KnowledgeChunk::count());
    }

    public function test_error_halfway_keeps_the_old_chunks_intact(): void
    {
        $this->fakeGemini();
        $entry = $this->service()->save(['title' => 'Phishing', 'content' => self::BODY])->fresh();
        Queue::fake();
        $this->service()->save(['content' => str_repeat('Jaga kata sandi Anda. ', 100)], $entry);
        Http::swap(new Factory);
        Http::fake(['gemini.test/*' => Http::sequence()->push(['embedding' => ['values' => [1, 2, 3]]])->push([], 500)]);

        try {
            $this->service()->ingest($entry->fresh());
            $this->fail('Expected the second chunk to fail.');
        } catch (KnowledgeIndexingException $e) {
            $this->assertTrue($e->retryable);
        }

        $this->assertSame(self::BODY, KnowledgeChunk::sole()->content);
    }

    public function test_outdated_vectors_are_not_stored_when_entry_changes_while_embedding(): void
    {
        $entry = $this->pendingEntry();
        Http::fake(['gemini.test/*' => function () use ($entry) {
            KnowledgeEntry::whereKey($entry->id)->update(['content' => 'Isi baru']);

            return Http::response(['embedding' => ['values' => [1, 2, 3]]]);
        }]);

        $this->service()->ingest($entry->fresh());

        $this->assertSame(0, KnowledgeChunk::count());
        $this->assertSame('pending', $entry->fresh()->index_status);
    }

    public function test_job_ignores_a_deleted_entry(): void
    {
        $entry = $this->pendingEntry();
        $this->service()->delete($entry);

        app()->call([new IndexKnowledgeEntryJob($entry->id), 'handle']);

        $this->assertSame(0, KnowledgeEntry::count());
    }

    public function test_unexpected_vector_size_fails(): void
    {
        Http::fake(['gemini.test/*' => Http::response(['embedding' => ['values' => [0.1]]])]);

        $entry = $this->service()->save(['title' => 'Phishing', 'content' => self::BODY]);

        $this->assertSame('failed', $entry->fresh()->index_status);
        $this->assertSame(0, KnowledgeChunk::count());
    }

    public function test_queries_and_the_older_model_use_their_own_request_format(): void
    {
        $this->fakeGemini();

        app(GeminiEmbedder::class)->embedQuery('Apa itu phishing?');
        Http::assertSent(fn (Request $request) => $request['content']['parts'][0]['text'] === 'task: search result | query: Apa itu phishing?');

        config(['knowledge.embedding.model' => 'gemini-embedding-001']);
        app(GeminiEmbedder::class)->embedDocument('Isi', 'Judul');
        Http::assertSent(fn (Request $request) => ($request['taskType'] ?? null) === 'RETRIEVAL_DOCUMENT'
            && $request['title'] === 'Judul' && $request['content']['parts'][0]['text'] === 'Isi');
    }

    public function test_import_stores_source_details_and_skips_unusable_content(): void
    {
        Queue::fake();
        $article = $this->article();
        $this->article(['slug' => 'draf', 'is_published' => false]);
        $this->article(['slug' => 'uji', 'content' => 'uji']);
        $flyer = Flyer::create(['title' => 'Flyer', 'description' => self::BODY, 'is_published' => true]);
        Flyer::create(['title' => 'Tanpa teks', 'description' => null, 'is_published' => true]);
        $material = LearningMaterial::create(['title' => 'Materi', 'description' => self::BODY, 'file_path' => 'a.pdf', 'file_type' => 'pdf']);
        LearningMaterial::create(['title' => 'Tanpa berkas', 'description' => self::BODY]);

        $this->artisan('knowledge:import')->assertSuccessful();

        $this->assertEquals([
            ['article', $article->id, '/artikel/mengenal-phishing', self::BODY],
            ['flyer', $flyer->id, "/flyer/{$flyer->id}", self::BODY],
            ['learning_material', $material->id, '/self-assessment', self::BODY],
        ], KnowledgeEntry::orderBy('source_type')->get()
            ->map(fn ($entry) => [$entry->source_type, $entry->source_id, $entry->source_url, $entry->content])->all());
        Queue::assertPushed(IndexKnowledgeEntryJob::class, 3);
    }

    public function test_import_again_updates_changes_and_keeps_admin_settings(): void
    {
        Queue::fake();
        $article = $this->article();
        $this->artisan('knowledge:import');
        KnowledgeEntry::sole()->update(['is_active' => false]);

        $this->artisan('knowledge:import');
        Queue::assertPushed(IndexKnowledgeEntryJob::class, 1);

        $article->update(['content' => self::BODY.' Selalu verifikasi.']);
        $this->artisan('knowledge:import');

        Queue::assertPushed(IndexKnowledgeEntryJob::class, 2);
        $this->assertStringEndsWith('Selalu verifikasi.', KnowledgeEntry::sole()->content);
        $this->assertFalse(KnowledgeEntry::sole()->is_active);
    }

    public function test_import_deletes_entries_of_unpublished_content_only(): void
    {
        $this->fakeGemini();
        $article = $this->article();
        $this->service()->save(['title' => 'FAQ', 'content' => self::BODY, 'type' => 'faq']);
        $this->artisan('knowledge:import');
        $this->assertSame(2, KnowledgeChunk::count());

        $article->update(['is_published' => false]);
        $this->artisan('knowledge:import', ['--type' => ['flyer']]);
        $this->assertSame(2, KnowledgeEntry::count());

        $this->artisan('knowledge:import');
        $this->assertSame('FAQ', KnowledgeEntry::sole()->title);
        $this->assertSame(1, KnowledgeChunk::count());
    }

    public function test_import_rejects_unknown_type(): void
    {
        $this->artisan('knowledge:import', ['--type' => ['video']])->assertFailed();
    }

    public function test_import_from_handles_one_source(): void
    {
        Queue::fake();
        $article = $this->article();

        $this->assertSame($article->id, $this->service()->importFrom('article', $article->id)->source_id);
        $this->assertNull($this->service()->importFrom('article', 999));
    }

    public function test_reindex_all_includes_indexed_entries(): void
    {
        $this->fakeGemini();
        $this->service()->save(['title' => 'Phishing', 'content' => self::BODY]);
        Queue::fake();

        $this->artisan('knowledge:reindex');
        Queue::assertNothingPushed();

        $this->artisan('knowledge:reindex', ['--all' => true]);
        Queue::assertPushed(IndexKnowledgeEntryJob::class, 1);
    }
}

<?php

namespace Tests\Feature;

use App\Models\KnowledgeChunk;
use App\Models\KnowledgeEntry;
use App\Services\RetrievalService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Pengujian PB007: pencarian kemiripan knowledge base (cosine similarity).
 *
 * Embedding pertanyaan di-fake lewat HTTP agar pengujian tidak memanggil
 * Gemini sungguhan, sedangkan perhitungan skor dan pemilihan top-k diuji
 * dengan vektor yang nilainya sudah diketahui.
 */
class KnowledgeRetrievalTest extends TestCase
{
    use DatabaseTransactions;

    private int $dimensions;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'knowledge.embedding.api_key' => 'test-key',
            'knowledge.embedding.base_url' => 'https://gemini.test/v1beta',
            'chatbot.rag.top_k' => 4,
            'chatbot.rag.min_score' => 0.60,
        ]);

        $this->dimensions = (int) config('knowledge.embedding.dimensions');

        KnowledgeChunk::query()->delete();
        KnowledgeEntry::query()->delete();

        Http::preventStrayRequests();
    }

    private function service(): RetrievalService
    {
        return app(RetrievalService::class);
    }

    /** Vektor query yang di-fake dari Gemini. */
    private function fakeQuery(array $components): array
    {
        $vector = $this->vector($components);
        Http::fake(['gemini.test/*' => Http::response(['embedding' => ['values' => $vector]])]);

        return $vector;
    }

    /** Lengkapi komponen awal dengan nol sampai dimensi embedding. */
    private function vector(array $components): array
    {
        return array_pad(array_map('floatval', $components), $this->dimensions, 0.0);
    }

    private function entry(array $attributes = []): KnowledgeEntry
    {
        return KnowledgeEntry::create([
            'title' => 'Mengenali Phishing',
            'content' => 'Phishing adalah upaya penipuan untuk mencuri data pribadi.',
            'type' => 'content',
            'source_type' => 'article',
            'source_id' => 7,
            'source_url' => '/artikel/mengenali-phishing',
            'is_active' => true,
            'index_status' => KnowledgeEntry::STATUS_INDEXED,
            ...$attributes,
        ]);
    }

    private function chunk(KnowledgeEntry $entry, array $components, int $index = 0): KnowledgeChunk
    {
        return $entry->chunks()->create([
            'chunk_index' => $index,
            'content' => "Isi chunk {$index}.",
            'embedding' => $this->vector($components),
            'embedding_model' => (string) config('knowledge.embedding.model'),
        ]);
    }

    public function test_mengambil_chunk_relevan_terurut_dan_menyertakan_metadata_sumber(): void
    {
        $this->fakeQuery([1, 0]);

        $entry = $this->entry();
        $paling = $this->chunk($entry, [1, 0], 0);          // skor 1.0
        $kedua = $this->chunk($entry, [0.8, 0.6], 1);       // skor 0.8
        $ketiga = $this->chunk($entry, [0.6, 0.8], 2);      // skor 0.6 (tepat ambang)
        $this->chunk($entry, [0.5, sqrt(0.75)], 3);         // skor 0.5 (dibuang)

        $results = $this->service()->retrieve('Apa itu phishing?');

        $this->assertSame([$paling->id, $kedua->id, $ketiga->id], array_column($results, 'chunk_id'));
        $this->assertEqualsWithDelta(1.0, $results[0]['score'], 0.0001);
        $this->assertEqualsWithDelta(0.8, $results[1]['score'], 0.0001);
        $this->assertEqualsWithDelta(0.6, $results[2]['score'], 0.0001);

        $this->assertSame([
            'chunk_id' => $paling->id,
            'knowledge_entry_id' => $entry->id,
            'title' => 'Mengenali Phishing',
            'content' => 'Isi chunk 0.',
            'source_url' => '/artikel/mengenali-phishing',
            'source_type' => 'article',
            'source_id' => 7,
            'score' => $results[0]['score'],
        ], $results[0]);
    }

    public function test_top_k_dan_ambang_minimal_mengikuti_konfigurasi(): void
    {
        $this->fakeQuery([1, 0]);

        $entry = $this->entry();
        $this->chunk($entry, [1, 0], 0);
        $this->chunk($entry, [0.8, 0.6], 1);

        config(['chatbot.rag.top_k' => 1]);
        $this->assertCount(1, $this->service()->retrieve('Apa itu phishing?'));

        config(['chatbot.rag.top_k' => 4, 'chatbot.rag.min_score' => 0.9]);
        $this->assertCount(1, $this->service()->retrieve('Apa itu phishing?'));

        config(['chatbot.rag.min_score' => 0.1]);
        $this->assertCount(2, $this->service()->retrieve('Apa itu phishing?'));
    }

    public function test_entri_pending_gagal_atau_nonaktif_tidak_pernah_dicari(): void
    {
        $this->fakeQuery([1, 0]);

        $valid = $this->entry();
        $validChunk = $this->chunk($valid, [1, 0], 0);

        foreach ([
            ['index_status' => KnowledgeEntry::STATUS_PENDING],
            ['index_status' => KnowledgeEntry::STATUS_FAILED],
            ['is_active' => false],
        ] as $attributes) {
            $entry = $this->entry($attributes);
            $this->chunk($entry, [1, 0]);
        }

        $this->assertSame([$validChunk->id], array_column($this->service()->retrieve('Apa itu phishing?'), 'chunk_id'));
    }

    public function test_tanpa_chunk_terindeks_tidak_memanggil_gemini(): void
    {
        $this->service()->retrieve('Apa itu phishing?');

        Http::assertNothingSent();
    }

    public function test_vektor_berdimensi_berbeda_dan_vektor_nol_dilewati(): void
    {
        $this->fakeQuery([1, 0]);

        $entry = $this->entry();

        // Dimensi tidak sesuai model embedding saat ini.
        $entry->chunks()->create([
            'chunk_index' => 0,
            'content' => 'Vektor lama.',
            'embedding' => [1.0],
            'embedding_model' => 'model-lama',
        ]);

        // Vektor nol tidak punya arah sehingga cosine tidak terdefinisi.
        $this->chunk($entry, [], 1);

        $this->assertSame([], $this->service()->retrieve('Apa itu phishing?'));
    }

    public function test_cosine_menolak_vektor_kosong_atau_berbeda_panjang(): void
    {
        $service = $this->service();

        $this->assertNull($service->cosine([], []));
        $this->assertNull($service->cosine([1.0, 0.0], [1.0]));
        $this->assertNull($service->cosine([0.0, 0.0], [1.0, 0.0]));

        $this->assertEqualsWithDelta(1.0, $service->cosine([1.0, 0.0], [2.0, 0.0]), 0.0001);
        $this->assertEqualsWithDelta(0.0, $service->cosine([1.0, 0.0], [0.0, 3.0]), 0.0001);
    }
}

<?php

namespace App\Services;

use App\Models\KnowledgeChunk;
use App\Support\GeminiEmbedder;

/**
 * Pencarian kemiripan knowledge base untuk RAG (PB007).
 *
 * Pertanyaan diubah menjadi vektor dengan GeminiEmbedder::embedQuery(),
 * lalu cosine similarity setiap chunk aktif dihitung di aplikasi (tanpa
 * extension vektor). Hanya chunk dengan skor >= chatbot.rag.min_score yang
 * diambil, maksimal chatbot.rag.top_k, sehingga prompt hanya berisi bahan
 * yang benar-benar relevan.
 */
class RetrievalService
{
    public function __construct(private readonly GeminiEmbedder $embedder) {}

    /**
     * Cari chunk paling mirip dengan pertanyaan.
     *
     * @return list<array{
     *     chunk_id: int,
     *     knowledge_entry_id: int,
     *     title: string,
     *     content: string,
     *     source_url: ?string,
     *     source_type: string,
     *     source_id: ?int,
     *     score: float
     * }>
     */
    public function retrieve(string $question): array
    {
        // Tanpa entri terindeks tidak ada yang bisa dicari. Berhenti sebelum
        // memanggil Gemini agar kuota tidak terbuang sia-sia.
        if (! $this->hasSearchableChunks()) {
            return [];
        }

        $query = array_map('floatval', $this->embedder->embedQuery($question)['vector']);
        $queryNorm = $this->norm($query);

        if ($queryNorm <= 0.0) {
            return [];
        }

        $minScore = (float) config('chatbot.rag.min_score', 0.60);
        $limit = max(1, (int) config('chatbot.rag.top_k', 4));
        $matches = [];

        // chunkById menjaga memori tetap kecil saat knowledge base membesar.
        KnowledgeChunk::query()
            ->whereHas('entry', fn ($query) => $query->searchable())
            ->with('entry:id,title,source_url,source_type,source_id')
            ->chunkById(200, function ($chunks) use (&$matches, $query, $queryNorm, $minScore) {
                foreach ($chunks as $chunk) {
                    $entry = $chunk->entry;

                    if ($entry === null) {
                        continue;
                    }

                    $vector = $chunk->vector();

                    // Model/dimensi berbeda menghasilkan skor yang tidak bermakna.
                    if (count($vector) !== count($query)) {
                        continue;
                    }

                    $score = $this->cosine($query, $vector, $queryNorm);

                    if ($score === null || $score < $minScore) {
                        continue;
                    }

                    $matches[] = [
                        'chunk_id' => $chunk->id,
                        'knowledge_entry_id' => $chunk->knowledge_entry_id,
                        'title' => (string) $entry->title,
                        'content' => $chunk->content,
                        'source_url' => $entry->source_url,
                        'source_type' => (string) $entry->source_type,
                        'source_id' => $entry->source_id,
                        'score' => $score,
                    ];
                }
            });

        // Skor tertinggi lebih dulu; chunk lama menang bila skornya sama.
        usort($matches, fn (array $a, array $b) => ($b['score'] <=> $a['score'])
            ?: ($a['chunk_id'] <=> $b['chunk_id']));

        return array_slice($matches, 0, $limit);
    }

    /**
     * Cosine similarity dua vektor. Null bila dimensi/norma tidak valid.
     *
     * @param  list<float>  $a
     * @param  list<float>  $b
     */
    public function cosine(array $a, array $b, ?float $normA = null): ?float
    {
        if ($a === [] || count($a) !== count($b)) {
            return null;
        }

        $dot = 0.0;
        $normB = 0.0;

        foreach ($a as $index => $value) {
            $other = (float) $b[$index];
            $dot += $value * $other;
            $normB += $other * $other;
        }

        $normA ??= $this->norm($a);

        if ($normA <= 0.0 || $normB <= 0.0) {
            return null;
        }

        return $dot / ($normA * sqrt($normB));
    }

    private function hasSearchableChunks(): bool
    {
        return KnowledgeChunk::query()
            ->whereHas('entry', fn ($query) => $query->searchable())
            ->exists();
    }

    /**
     * @param  list<float>  $vector
     */
    private function norm(array $vector): float
    {
        $sum = 0.0;

        foreach ($vector as $value) {
            $sum += $value * $value;
        }

        return sqrt($sum);
    }
}

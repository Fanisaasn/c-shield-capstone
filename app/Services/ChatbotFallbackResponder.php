<?php

namespace App\Services;

use App\Models\Article;
use App\Models\KnowledgeEntry;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Throwable;

/**
 * Jawaban cadangan chatbot (PB004.3).
 *
 * Dipakai ketika model AI gagal menyusun jawaban karena error, timeout, rate
 * limit, atau kuota habis. Service ini:
 * - menyusun pesan cadangan yang ramah;
 * - mencari artikel terbit dan FAQ aktif yang relevan sebagai tautan rujukan;
 * - menandai jawaban sebagai fallback.
 */
class ChatbotFallbackResponder
{
    /**
     * Susun jawaban cadangan beserta sumber terkait.
     *
     * @return array{content: string, sources: array<int, array<string, mixed>>, is_fallback: bool}
     */
    public function answer(string $content, ?string $product = null): array
    {
        return [
            'content' => (string) config('chatbot.ai_failure_message', config('chatbot.fallback_message')),
            'sources' => $this->sources($content, $product),
            'is_fallback' => true,
        ];
    }

    /**
     * Petakan exception AI menjadi alasan ringkas untuk log.
     */
    public function reason(Throwable $exception): string
    {
        return match (true) {
            $exception instanceof InsufficientCreditsException => 'quota',
            $exception instanceof RateLimitedException => 'rate_limited',
            $exception instanceof ProviderConnectionException => 'timeout',
            $exception instanceof ProviderOverloadedException => 'overloaded',
            $exception instanceof InvalidApiKeyException => 'invalid_api_key',
            default => 'error',
        };
    }

    /**
     * Cari artikel/FAQ yang relevan. Bila tidak ada yang cocok, tampilkan
     * artikel terbaru agar pengguna tetap mendapat rujukan yang berguna.
     *
     * @return array<int, array<string, mixed>>
     */
    private function sources(string $content, ?string $product): array
    {
        // Kegagalan pencarian rujukan tidak boleh membuat fallback ikut gagal.
        try {
            $keywords = $this->keywords($content, $product);

            $articles = $this->articles($keywords);
            $faqs = $this->faqs($keywords);

            if ($articles->isEmpty() && $faqs->isEmpty()) {
                $articles = $this->articles([]);
            }

            $sources = $articles
                ->map(fn (Article $article) => [
                    'type' => 'article',
                    'id' => $article->id,
                    'title' => $article->title,
                    'url' => $this->articleUrl($article),
                ])
                ->concat($faqs->map(fn (KnowledgeEntry $entry) => [
                    'type' => 'faq',
                    'id' => $entry->id,
                    'title' => $entry->title,
                    'url' => $this->faqUrl($entry),
                ]));

            return $sources
                ->take(max(0, (int) config('chatbot.fallback.source_limit', 4)))
                ->values()
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Artikel terbit yang judul/ringkasan/isinya memuat kata kunci pertanyaan.
     *
     * @param  array<int, string>  $keywords
     * @return Collection<int, Article>
     */
    private function articles(array $keywords): Collection
    {
        $query = Article::query()->where('is_published', true);

        if ($keywords !== []) {
            $query->where(function ($query) use ($keywords) {
                foreach ($keywords as $keyword) {
                    $query->orWhere('title', 'like', "%{$keyword}%")
                        ->orWhere('excerpt', 'like', "%{$keyword}%")
                        ->orWhere('content', 'like', "%{$keyword}%");
                }
            });
        }

        return $query
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->limit(max(0, (int) config('chatbot.fallback.article_limit', 2)))
            ->get(['id', 'title', 'slug', 'source_url']);
    }

    /**
     * FAQ aktif yang judul/isi-nya memuat kata kunci pertanyaan.
     *
     * @param  array<int, string>  $keywords
     * @return Collection<int, KnowledgeEntry>
     */
    private function faqs(array $keywords): Collection
    {
        if ($keywords === []) {
            return collect();
        }

        return KnowledgeEntry::query()
            ->where('is_active', true)
            ->where('type', 'faq')
            ->where(function ($query) use ($keywords) {
                foreach ($keywords as $keyword) {
                    $query->orWhere('title', 'like', "%{$keyword}%")
                        ->orWhere('content', 'like', "%{$keyword}%");
                }
            })
            ->orderBy('sort_order')
            ->orderBy('id')
            ->limit(max(0, (int) config('chatbot.fallback.faq_limit', 2)))
            ->get(['id', 'title', 'source_url', 'source_type', 'source_id']);
    }

    // URL artikel: pakai tautan sumber bila ada, jika tidak halaman artikel internal.
    private function articleUrl(Article $article): ?string
    {
        if (is_string($article->source_url) && $article->source_url !== '') {
            return $article->source_url;
        }

        return $article->slug !== '' ? route('articles.show', $article->slug) : null;
    }

    // URL FAQ: sumber langsung, atau artikel asal bila entri berasal dari artikel.
    private function faqUrl(KnowledgeEntry $entry): ?string
    {
        if (is_string($entry->source_url) && $entry->source_url !== '') {
            return $entry->source_url;
        }

        if ($entry->source_type === 'article' && $entry->source_id !== null) {
            $slug = Article::query()->whereKey($entry->source_id)->value('slug');

            return is_string($slug) && $slug !== '' ? route('articles.show', $slug) : null;
        }

        return null;
    }

    /**
     * Ambil maksimal lima kata bermakna (minimal 4 huruf, bukan kata umum).
     * Hanya huruf/angka agar tidak ada wildcard LIKE dari input pengguna.
     *
     * @return array<int, string>
     */
    private function keywords(string $content, ?string $product): array
    {
        $stopwords = [
            'yang', 'dengan', 'untuk', 'adalah', 'apa', 'itu', 'saya', 'bisa',
            'bagaimana', 'cara', 'dan', 'atau', 'ini', 'kah', 'nya', 'dari',
            'pada', 'akan', 'tidak', 'juga', 'sudah', 'kalau', 'mengenali',
            'tolong', 'mohon', 'ingin', 'mau', 'adakah', 'apakah', 'kenapa',
        ];

        $text = Str::lower(trim($content.' '.($product ?? '')));

        preg_match_all('/[a-z0-9]+/u', $text, $matches);

        $keywords = array_values(array_unique(array_filter(
            $matches[0],
            fn (string $word) => strlen($word) >= 4 && ! in_array($word, $stopwords, true)
        )));

        return array_slice($keywords, 0, 5);
    }
}

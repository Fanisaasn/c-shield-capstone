<?php

namespace App\Support;

use App\Exceptions\KnowledgeIndexingException;
use App\Jobs\IndexKnowledgeEntryJob;
use App\Models\Article;
use App\Models\Flyer;
use App\Models\KnowledgeEntry;
use App\Models\LearningMaterial;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Turns official C-SHIELD content into the chatbot's knowledge base:
 * import -> clean -> chunk -> embed -> knowledge_chunks.
 */
class KnowledgeIngestionService
{
    public const SOURCE_TYPES = ['article', 'learning_material', 'flyer'];

    private int $chunkSize;

    private int $chunkOverlap;

    public function __construct(private GeminiEmbedder $embedder)
    {
        $this->chunkSize = config('knowledge.chunk.size');
        $this->chunkOverlap = config('knowledge.chunk.overlap');

        // Chunks may end halfway through the window, so a larger overlap
        // could keep chunk() from moving forward.
        if ($this->chunkSize < 1 || $this->chunkOverlap < 0 || $this->chunkOverlap * 2 >= $this->chunkSize) {
            throw new InvalidArgumentException('KNOWLEDGE_CHUNK_OVERLAP must be less than half of KNOWLEDGE_CHUNK_SIZE.');
        }
    }

    /**
     * Create or update an entry, and queue its indexing when its text changed.
     */
    public function save(array $data, ?KnowledgeEntry $entry = null): KnowledgeEntry
    {
        if (array_key_exists('content', $data)) {
            $data['content'] = $this->clean($data['content']);
        }

        $entry ??= new KnowledgeEntry;
        $entry->fill($data);
        $textChanged = ! $entry->exists || $entry->isDirty(['title', 'content']);

        if (! $textChanged) {
            $entry->save();

            return $entry;
        }

        $this->queueIndexing($entry);

        return $entry;
    }

    /**
     * Mark the entry as waiting and index it in the background.
     */
    public function queueIndexing(KnowledgeEntry $entry): void
    {
        $entry->forceFill([
            'index_status' => KnowledgeEntry::STATUS_PENDING,
            'index_error' => null,
            'indexed_at' => null,
        ])->save();

        IndexKnowledgeEntryJob::dispatch($entry->id)->afterCommit();
    }

    /**
     * Import one article, learning material, or flyer, updating the entry it
     * was imported to before. Returns null if the content cannot be used
     * (missing, unpublished, or almost no text).
     */
    public function importFrom(string $sourceType, int $sourceId): ?KnowledgeEntry
    {
        $source = $this->sources($sourceType)->firstWhere('source_id', $sourceId);

        return $source ? $this->importSource($source) : null;
    }

    /**
     * Import all usable content of one type, and delete entries whose source
     * was deleted or unpublished so the chatbot stops answering from them.
     *
     * @return array{created: int, updated: int, unchanged: int, deleted: int}
     */
    public function importAll(string $sourceType): array
    {
        $result = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'deleted' => 0];
        $sources = $this->sources($sourceType);

        foreach ($sources as $source) {
            $entry = $this->importSource($source);
            $result[match (true) {
                $entry->wasRecentlyCreated => 'created',
                $entry->wasChanged(['title', 'content', 'source_url']) => 'updated',
                default => 'unchanged',
            }]++;
        }

        KnowledgeEntry::query()
            ->where('source_type', $sourceType)
            ->whereNotIn('source_id', $sources->pluck('source_id'))
            ->get()
            ->each(function (KnowledgeEntry $entry) use (&$result) {
                $this->delete($entry);
                $result['deleted']++;
            });

        return $result;
    }

    /**
     * Chunk and embed an entry, then replace its old chunks in one transaction.
     *
     * @throws KnowledgeIndexingException
     */
    public function ingest(KnowledgeEntry $entry): void
    {
        $chunks = $this->chunk($entry->content);

        if ($chunks === []) {
            throw new KnowledgeIndexingException('Isi entri kosong sehingga tidak dapat diindeks.');
        }

        // Call Gemini before the transaction so no rows stay locked meanwhile.
        $rows = [];
        foreach ($chunks as $index => $content) {
            $embedding = $this->embedder->embedDocument($content, $entry->title);
            $rows[] = [
                'chunk_index' => $index,
                'content' => $content,
                'token_count' => $embedding['tokens'],
                'embedding' => $embedding['vector'],
                'embedding_model' => $this->embedder->model(),
            ];
        }

        DB::transaction(function () use ($entry, $rows) {
            $current = KnowledgeEntry::query()->lockForUpdate()->find($entry->id);

            // Deleted or edited while embedding: these vectors are outdated,
            // and an edit has queued its own job.
            if (! $current || $current->title !== $entry->title || $current->content !== $entry->content) {
                return;
            }

            $current->chunks()->delete();
            $current->chunks()->createMany($rows);
            $current->forceFill([
                'index_status' => KnowledgeEntry::STATUS_INDEXED,
                'index_error' => null,
                'indexed_at' => now(),
            ])->save();
        });
    }

    /**
     * Delete an entry; its chunks go with it (cascade on delete).
     */
    public function delete(KnowledgeEntry $entry): void
    {
        $entry->delete();
    }

    /**
     * Convert HTML (from the Trix editor) to plain text, keeping line breaks
     * between blocks so that chunk() can split on them.
     */
    public function clean(?string $html): string
    {
        $text = mb_scrub((string) $html, 'UTF-8');
        $text = preg_replace('#<(script|style)\b[^>]*>.*?</\1\s*>#is', ' ', $text);
        // File name and size that Trix prints under an uploaded image.
        $text = preg_replace('#<span class="attachment__(?:name|size)">.*?</span>#is', ' ', $text);
        $text = preg_replace('#<br\s*/?>|</(?:p|div|li|ul|ol|h[1-6]|blockquote|pre|tr|figure)\s*>#i', "\n", $text);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace(["\r\n", "\r", "\u{200B}", "\u{FEFF}"], ["\n", "\n", '', ''], $text);
        $text = preg_replace('/[^\S\n]+/u', ' ', $text);
        $text = preg_replace('/ ?\n ?/', "\n", $text);

        return trim(preg_replace('/\n{3,}/', "\n\n", $text));
    }

    /**
     * Split text into overlapping chunks, preferably at the end of a line or
     * sentence, otherwise between words.
     *
     * @return list<string>
     */
    public function chunk(string $text): array
    {
        $text = trim($text);
        $length = mb_strlen($text);
        $chunks = [];
        $start = 0;

        while ($start < $length) {
            $window = mb_substr($text, $start, $this->chunkSize);

            if ($start + $this->chunkSize >= $length) {
                $chunks[] = trim($window);
                break;
            }

            $end = $start + $this->breakPoint($window);
            $chunks[] = trim(mb_substr($text, $start, $end - $start));

            // Begin the overlap at a whole word when there is one.
            $overlap = mb_substr($text, $end - $this->chunkOverlap, $this->chunkOverlap);
            $start = $end - $this->chunkOverlap;
            if (preg_match('/^\S*\s+(?=\S)/u', $overlap, $partialWord)) {
                $start += mb_strlen($partialWord[0]);
            }
        }

        return array_values(array_filter($chunks, fn (string $chunk) => $chunk !== ''));
    }

    /**
     * Where to end a full window, always in its second half.
     */
    private function breakPoint(string $window): int
    {
        foreach (['/^.*(?:\n|[.!?](?=\s))/su', '/^.*\s/su'] as $pattern) {
            if (preg_match($pattern, $window, $match) && mb_strlen($match[0]) * 2 >= $this->chunkSize) {
                return mb_strlen($match[0]);
            }
        }

        return mb_strlen($window);
    }

    private function importSource(array $source): KnowledgeEntry
    {
        $entry = KnowledgeEntry::query()
            ->where('source_type', $source['source_type'])
            ->where('source_id', $source['source_id'])
            ->first();

        return $this->save($source, $entry);
    }

    /**
     * Usable content of one type as knowledge entry attributes. Source URLs
     * are relative so they do not depend on APP_URL.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function sources(string $sourceType): Collection
    {
        $sources = match ($sourceType) {
            'article' => Article::query()->where('is_published', true)->get()->map(fn (Article $article) => [
                'source_id' => $article->id,
                'title' => $article->title,
                'content' => $article->content,
                'source_url' => route('articles.show', $article, false),
            ]),
            'flyer' => Flyer::query()->where('is_published', true)->get()->map(fn (Flyer $flyer) => [
                'source_id' => $flyer->id,
                'title' => $flyer->title,
                'content' => $flyer->description,
                'source_url' => route('flyers.show', $flyer, false),
            ]),
            // Materials have no public page of their own; they are opened
            // through the self-assessment.
            'learning_material' => LearningMaterial::readySequence()->toBase()->map(fn (LearningMaterial $material) => [
                'source_id' => $material->id,
                'title' => $material->title,
                'content' => $material->description,
                'source_url' => route('self-assessment.index', [], false),
            ]),
            default => throw new InvalidArgumentException("Unknown source type: {$sourceType}"),
        };

        return $sources->toBase()
            ->map(fn (array $source) => [...$source, 'source_type' => $sourceType, 'type' => 'content'])
            ->filter(fn (array $source) => Str::length($this->clean($source['content'])) >= config('knowledge.min_content_length'))
            ->values();
    }
}

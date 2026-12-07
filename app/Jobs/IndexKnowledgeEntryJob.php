<?php

namespace App\Jobs;

use App\Exceptions\KnowledgeIndexingException;
use App\Models\KnowledgeEntry;
use App\Support\KnowledgeIngestionService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use Throwable;

/**
 * Chunks and embeds one knowledge base entry in the background.
 */
class IndexKnowledgeEntryJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * Must stay below the queue's retry_after (90 seconds), or a second
     * worker would pick up the job while it is still running.
     */
    public int $timeout = 80;

    public bool $failOnTimeout = true;

    public function __construct(public int $entryId) {}

    /**
     * Seconds to wait before each retry; Gemini quotas reset per minute.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(KnowledgeIngestionService $service): void
    {
        $entry = KnowledgeEntry::find($this->entryId);

        if (! $entry) {
            return;
        }

        try {
            $service->ingest($entry);
        } catch (KnowledgeIndexingException $e) {
            if ($e->retryable) {
                throw $e;
            }

            $this->fail($e);
        }
    }

    /**
     * Called once no retries are left; see "php artisan knowledge:reindex".
     */
    public function failed(?Throwable $exception): void
    {
        $message = $exception instanceof KnowledgeIndexingException
            ? $exception->getMessage()
            : 'Terjadi kesalahan saat mengindeks entri. Periksa log aplikasi.';

        KnowledgeEntry::query()->whereKey($this->entryId)->update([
            'index_status' => KnowledgeEntry::STATUS_FAILED,
            'index_error' => Str::limit($message, 1000),
            'indexed_at' => null,
        ]);
    }
}

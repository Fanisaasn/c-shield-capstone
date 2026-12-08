<?php

namespace App\Console\Commands;

use App\Models\KnowledgeEntry;
use App\Support\KnowledgeIngestionService;
use Illuminate\Console\Command;

class ReindexKnowledge extends Command
{
    protected $signature = 'knowledge:reindex
        {--all : Also reindex entries that are already indexed, e.g. after changing the embedding model}';

    protected $description = 'Queue failed and pending chatbot knowledge base entries for indexing again';

    public function handle(KnowledgeIngestionService $service): int
    {
        $entries = KnowledgeEntry::query()
            ->when(! $this->option('all'), fn ($query) => $query->where('index_status', '!=', KnowledgeEntry::STATUS_INDEXED))
            ->get();

        $entries->each(fn (KnowledgeEntry $entry) => $service->queueIndexing($entry));

        $this->info("Queued {$entries->count()} entries for indexing.");

        return self::SUCCESS;
    }
}

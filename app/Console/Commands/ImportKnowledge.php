<?php

namespace App\Console\Commands;

use App\Support\KnowledgeIngestionService;
use Illuminate\Console\Command;

class ImportKnowledge extends Command
{
    protected $signature = 'knowledge:import
        {--type=* : Only import this type (article, learning_material, flyer); may be repeated}';

    protected $description = 'Import published articles, learning materials, and flyers into the chatbot knowledge base';

    public function handle(KnowledgeIngestionService $service): int
    {
        $types = $this->option('type') ?: KnowledgeIngestionService::SOURCE_TYPES;

        if ($unknown = array_diff($types, KnowledgeIngestionService::SOURCE_TYPES)) {
            $this->error('Unknown type: '.implode(', ', $unknown).'. Use: '.implode(', ', KnowledgeIngestionService::SOURCE_TYPES).'.');

            return self::INVALID;
        }

        $rows = [];
        foreach (array_unique($types) as $type) {
            $rows[] = [$type, ...array_values($service->importAll($type))];
        }

        $this->table(['Type', 'Created', 'Updated', 'Unchanged', 'Deleted'], $rows);
        $this->info('New and changed entries are queued for indexing; run "php artisan queue:work" if no worker is running.');

        return self::SUCCESS;
    }
}

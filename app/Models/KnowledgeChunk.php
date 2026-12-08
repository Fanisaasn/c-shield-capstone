<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A piece of a knowledge base entry with its embedding (the vector store).
 */
class KnowledgeChunk extends Model
{
    protected $fillable = [
        'knowledge_entry_id',
        'chunk_index',
        'content',
        'token_count',
        'embedding',
        'embedding_model',
    ];

    protected function casts(): array
    {
        return [
            'chunk_index' => 'integer',
            'token_count' => 'integer',
            'embedding' => 'array',
        ];
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(KnowledgeEntry::class, 'knowledge_entry_id');
    }

    /**
     * @return list<float>
     */
    public function vector(): array
    {
        return array_map('floatval', $this->embedding ?? []);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One text the chatbot may answer from: imported C-SHIELD content or a
 * manual entry/FAQ. Create and change entries through
 * KnowledgeIngestionService::save() so that they are (re)indexed.
 */
class KnowledgeEntry extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_INDEXED = 'indexed';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'title',
        'content',
        'type',
        'source_type',
        'source_id',
        'source_url',
        'is_quick_reply',
        'is_active',
        'sort_order',
        'index_status',
        'index_error',
        'indexed_at',
    ];

    protected $attributes = [
        'type' => 'content',
        'source_type' => 'manual',
        'is_quick_reply' => false,
        'is_active' => true,
        'sort_order' => 0,
        'index_status' => self::STATUS_PENDING,
    ];

    protected function casts(): array
    {
        return [
            'source_id' => 'integer',
            'is_quick_reply' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
            'indexed_at' => 'datetime',
        ];
    }

    public function chunks(): HasMany
    {
        return $this->hasMany(KnowledgeChunk::class)->orderBy('chunk_index');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Active entries whose chunks match their current text. Retrieval must
     * use this scope: a pending or failed entry can still have old chunks.
     */
    public function scopeSearchable(Builder $query): Builder
    {
        return $query->active()->where('index_status', self::STATUS_INDEXED);
    }

    public function scopeQuickReplies(Builder $query): Builder
    {
        return $query->active()
            ->where('type', 'faq')
            ->where('is_quick_reply', true)
            ->orderBy('sort_order')
            ->orderBy('id');
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Entri knowledge base chatbot (SDD 4.2 tabel 20).
 *
 * Untuk PB002 model ini baru dipakai membaca quick reply dan pencarian
 * teks sederhana. Pipeline embedding & pengelolaan admin menyusul pada
 * task knowledge base.
 */
class KnowledgeEntry extends Model
{
    // Kolom sesuai migrasi knowledge_entries.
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

    // Flag & tanggal dikembalikan dengan tipe yang benar.
    protected function casts(): array
    {
        return [
            'is_quick_reply' => 'boolean',
            'is_active' => 'boolean',
            'indexed_at' => 'datetime',
        ];
    }
}

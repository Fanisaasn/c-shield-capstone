<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Sesi percakapan chatbot anonim (SDD 4.2 tabel 18).
 * Yang disimpan hanya hash token; token asli hanya dipegang oleh client.
 */
class ChatSession extends Model
{
    // Kolom yang boleh diisi massal dari service chatbot.
    protected $fillable = [
        'session_token',
        'question_count',
        'started_at',
        'last_activity_at',
    ];

    // Pastikan angka & waktu dikembalikan dengan tipe yang benar.
    protected function casts(): array
    {
        return [
            'question_count' => 'integer',
            'started_at' => 'datetime',
            'last_activity_at' => 'datetime',
        ];
    }

    // Satu sesi memiliki banyak pesan; pesan ikut terhapus bila sesi dihapus (cascade di migrasi).
    public function messages(): HasMany
    {
        return $this->hasMany(ChatMessage::class);
    }

    // Cari sesi memakai token asli dari client, dibandingkan dengan hash sha256 di database.
    public function scopeByRawToken(Builder $query, string $rawToken): Builder
    {
        return $query->where('session_token', hash('sha256', $rawToken));
    }
}

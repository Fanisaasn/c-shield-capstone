<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Log satu pesan chatbot: pertanyaan User (role "user") atau jawaban bot
 * (role "assistant") beserta metadata analitiknya (SDD 4.2 tabel 19).
 */
class ChatMessage extends Model
{
    // PB010: nilai rating yang diterima endpoint penilaian jawaban.
    public const RATINGS = ['helpful', 'not_helpful'];

    // Kolom yang diisi oleh ChatbotService saat menyimpan percakapan.
    protected $fillable = [
        'chat_session_id',
        'role',
        'content',
        'intent',
        'detected_product',
        'sources',
        'is_fallback',
        'rating',
        'rated_at',
        'response_time_ms',
    ];

    // sources disimpan sebagai JSON, jadi otomatis di-cast menjadi array.
    protected function casts(): array
    {
        return [
            'sources' => 'array',
            'is_fallback' => 'boolean',
            'rated_at' => 'datetime',
            'response_time_ms' => 'integer',
        ];
    }

    // Setiap pesan dimiliki oleh satu sesi chatbot.
    public function session(): BelongsTo
    {
        return $this->belongsTo(ChatSession::class, 'chat_session_id');
    }
}

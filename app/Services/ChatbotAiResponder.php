<?php

namespace App\Services;

use App\Ai\Agents\CyberSecurityAgent;
use App\Models\ChatMessage;
use App\Models\ChatSession;

/**
 * Menyusun jawaban chatbot melalui Laravel AI SDK (PB004.1).
 */
class ChatbotAiResponder
{
    /**
     * Kirim pertanyaan ke agent beserta riwayat sesi sebagai konteks.
     *
     * Pesan user yang sedang diproses dikecualikan dari riwayat karena pesan
     * tersebut sudah dikirim sebagai prompt utama.
     */
    public function answer(ChatSession $session, string $message, ?int $excludeMessageId = null): string
    {
        $agent = new CyberSecurityAgent($this->history($session, $excludeMessageId));

        return trim($agent->prompt($message)->text);
    }

    /**
     * Ambil riwayat dari yang terlama ke terbaru, dibatasi agar konteks tidak
     * tumbuh tanpa kendali.
     *
     * @return array<int, array{role: string, content: string}>
     */
    private function history(ChatSession $session, ?int $excludeMessageId): array
    {
        return $session->messages()
            ->when($excludeMessageId !== null, fn ($query) => $query->where('id', '!=', $excludeMessageId))
            ->latest('id')
            ->limit(max(0, (int) config('chatbot.ai.history_limit', 20)))
            ->get(['role', 'content'])
            ->reverse()
            ->map(fn (ChatMessage $message) => [
                'role' => $message->role,
                'content' => $message->content,
            ])
            ->values()
            ->all();
    }
}

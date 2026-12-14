<?php

namespace App\Services;

use App\Ai\Agents\CyberSecurityAgent;
use App\Models\ChatMessage;
use App\Models\ChatSession;
use Illuminate\Support\Str;

/**
 * Menyusun jawaban chatbot melalui Laravel AI SDK (PB004.1).
 *
 * PB007: agent menerima bahan hasil RetrievalService, lalu jawaban dikembalikan
 * beserta sources[] yang diturunkan dari bahan tersebut (bukan karangan model).
 * Bila model menyatakan bahan tidak memuat jawaban, jawaban diganti dengan
 * pesan "tidak tersedia" dan sumber dikosongkan.
 */
class ChatbotAiResponder
{
    /**
     * Kirim pertanyaan ke agent beserta riwayat sesi dan bahan RAG.
     *
     * Pesan user yang sedang diproses dikecualikan dari riwayat karena pesan
     * tersebut sudah dikirim sebagai prompt utama.
     *
     * @param  list<array<string, mixed>>  $context
     * @return array{content: string, sources: list<array<string, mixed>>, is_fallback: bool}
     */
    public function answer(ChatSession $session, string $message, ?int $excludeMessageId = null, array $context = []): array
    {
        $agent = new CyberSecurityAgent($this->history($session, $excludeMessageId), $context);

        $content = trim($agent->prompt($message)->text);

        // Model tidak mengembalikan teks: biarkan ChatbotService memakai fallback.
        if ($content === '') {
            return ['content' => '', 'sources' => [], 'is_fallback' => false];
        }

        // PB007: bahan ada tetapi tidak memuat jawabannya.
        if ($this->isNoContext($content)) {
            return [
                'content' => (string) config('chatbot.rag.no_context_message'),
                'sources' => [],
                'is_fallback' => true,
            ];
        }

        return [
            'content' => $content,
            'sources' => $this->sources($context),
            'is_fallback' => false,
        ];
    }

    /**
     * Apakah jawaban model berupa penanda "bahan tidak memuat jawaban".
     */
    private function isNoContext(string $content): bool
    {
        $marker = trim((string) config('chatbot.rag.no_context_marker'));

        return $marker !== '' && Str::contains(Str::upper($content), Str::upper($marker));
    }

    /**
     * Ubah bahan retrieval menjadi daftar sumber untuk widget.
     *
     * Bentuknya sama dengan sumber fallback PB004.3: type, id, title, url.
     * Sumber di-dedupe agar beberapa chunk dari artikel yang sama tampil sekali.
     *
     * @param  list<array<string, mixed>>  $context
     * @return list<array{type: string, id: int, title: string, url: ?string}>
     */
    private function sources(array $context): array
    {
        $sources = [];

        foreach ($context as $item) {
            $type = $this->sourceType((string) ($item['source_type'] ?? ''));
            $id = $this->sourceId($item, $type);
            $url = $item['source_url'] ?? null;
            $key = is_string($url) && $url !== '' ? 'url:'.$url : "{$type}:{$id}";

            if (isset($sources[$key])) {
                continue;
            }

            $sources[$key] = [
                'type' => $type,
                'id' => $id,
                'title' => (string) ($item['title'] ?? ''),
                'url' => $url,
            ];
        }

        return array_values($sources);
    }

    // Tipe sumber mengikuti kontrak widget; konten non-artikel/flyer menjadi
    // knowledge_entry (termasuk materi pembelajaran dan entri manual).
    private function sourceType(string $sourceType): string
    {
        return in_array($sourceType, ['article', 'flyer'], true) ? $sourceType : 'knowledge_entry';
    }

    private function sourceId(array $item, string $type): int
    {
        $id = $type === 'knowledge_entry'
            ? ($item['knowledge_entry_id'] ?? null)
            : ($item['source_id'] ?? $item['knowledge_entry_id'] ?? null);

        return (int) $id;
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

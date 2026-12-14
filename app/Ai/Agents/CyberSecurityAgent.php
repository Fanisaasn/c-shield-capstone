<?php

namespace App\Ai\Agents;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Promptable;
use Stringable;

/**
 * Agent keamanan siber C-SHIELD (PB004.1, diperluas pada PB007).
 *
 * Riwayat sesi dikirim melalui kontrak Conversational agar model dapat
 * memahami konteks percakapan tanpa menyimpan state di sisi provider.
 * Bahan hasil retrieval RAG dikirim melalui instructions() beserta aturan
 * sitasi, sehingga model hanya menjawab dari knowledge base resmi.
 */
class CyberSecurityAgent implements Agent, Conversational
{
    use Promptable;

    /**
     * @param  array<int, array{role: string, content: string}>  $history
     * @param  list<array{title?: string, content?: string, source_url?: ?string}>  $context
     */
    public function __construct(
        private readonly array $history = [],
        private readonly array $context = [],
    ) {}

    public function instructions(): Stringable|string
    {
        $instructions = (string) config('chatbot.system_prompt');

        // Tanpa bahan, agent tetap dapat menjawab seperti PB004.1.
        if ($this->context === []) {
            return $instructions;
        }

        return $instructions
            ."\n\n".(string) config('chatbot.rag.instructions')
            ."\n\nBAHAN RUJUKAN:\n".$this->materials();
    }

    /**
     * Bahan bernomor [1], [2], ... agar model dapat menyebut sumbernya.
     */
    private function materials(): string
    {
        $materials = [];

        foreach (array_values($this->context) as $index => $item) {
            $url = trim((string) ($item['source_url'] ?? ''));
            $title = trim((string) ($item['title'] ?? ''));

            $materials[] = sprintf(
                "[%d] %s%s\n%s",
                $index + 1,
                $title !== '' ? $title : 'Tanpa judul',
                $url !== '' ? " ({$url})" : '',
                trim((string) ($item['content'] ?? '')),
            );
        }

        return implode("\n\n", $materials);
    }

    /**
     * @return list<Message>
     */
    public function messages(): iterable
    {
        $messages = [];

        foreach ($this->history as $message) {
            $role = $message['role'] ?? null;
            $content = $message['content'] ?? null;

            // Hanya pesan user/assistant yang boleh masuk ke konteks model.
            if (! in_array($role, ['user', 'assistant'], true) || ! is_string($content) || trim($content) === '') {
                continue;
            }

            $messages[] = new Message($role, $content);
        }

        return $messages;
    }

    public function provider(): string
    {
        return (string) config('chatbot.ai.provider', 'gemini');
    }

    public function model(): string
    {
        return (string) config('chatbot.ai.model', 'gemini-3.5-flash-lite');
    }

    public function timeout(): int
    {
        return max(1, (int) config('chatbot.ai.timeout', 30));
    }
}

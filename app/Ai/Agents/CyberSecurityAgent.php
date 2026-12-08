<?php

namespace App\Ai\Agents;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Promptable;
use Stringable;

/**
 * Agent keamanan siber C-SHIELD (PB004.1).
 *
 * Riwayat sesi dikirim melalui kontrak Conversational agar model dapat
 * memahami konteks percakapan tanpa menyimpan state di sisi provider.
 */
class CyberSecurityAgent implements Agent, Conversational
{
    use Promptable;

    /**
     * @param  array<int, array{role: string, content: string}>  $history
     */
    public function __construct(private readonly array $history = []) {}

    public function instructions(): Stringable|string
    {
        return (string) config('chatbot.system_prompt');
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

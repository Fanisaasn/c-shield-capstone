<?php

namespace App\Services;

use Illuminate\Support\Str;

/**
 * Guardrail topik chatbot (PB004.2).
 *
 * Menentukan apakah sebuah pesan masih berada pada topik keamanan siber
 * sebelum diteruskan ke model. Dengan memusatkan aturan di sini, daftar kata
 * kunci bisa diubah lewat config/chatbot.php tanpa menyentuh service utama.
 */
class ChatbotTopicGuard
{
    /**
     * Klasifikasi sederhana: vulnerability / knowledge / out_of_topic.
     */
    public function classify(string $content): string
    {
        $text = Str::lower($content);

        // Produk yang dikenal juga menandakan pertanyaan kerentanan produk.
        if (Str::contains($text, $this->keywords('vulnerability')) || $this->product($text) !== null) {
            return 'vulnerability';
        }

        if (Str::contains($text, $this->keywords('knowledge'))) {
            return 'knowledge';
        }

        return 'out_of_topic';
    }

    // Cek cepat apakah pesan masih pada topik keamanan siber.
    public function isOnTopic(string $content): bool
    {
        return $this->classify($content) !== 'out_of_topic';
    }

    // Deteksi produk dari daftar kata kunci di config/chatbot.php.
    public function product(string $content): ?string
    {
        $text = Str::lower($content);

        foreach (config('chatbot.products', []) as $keyword => $name) {
            if (str_contains($text, $keyword)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    private function keywords(string $type): array
    {
        return (array) config("chatbot.topics.{$type}_keywords", []);
    }
}

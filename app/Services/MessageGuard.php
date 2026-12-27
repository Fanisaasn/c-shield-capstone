<?php

namespace App\Services;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Normalizer;

/**
 * MessageGuard (PB003, SDD 3.8 poin 3-4 dan 6.1).
 *
 * Satu pintu pengamanan pesan chatbot:
 * - validate(): pesan wajib diisi dan maksimal 500 karakter; gagal = 422.
 * - sanitize(): membersihkan input sebelum disimpan atau diproses model.
 * - escape():   meng-escape keluaran (jawaban model maupun riwayat) agar
 *               aman ditampilkan widget tanpa risiko XSS.
 */
class MessageGuard
{
    // Karakter tak terlihat yang sering dipakai untuk menyamarkan payload:
    // zero-width space/non-joiner, penanda arah teks (bidi), word joiner, BOM.
    // Zero-width joiner (U+200D) sengaja dibiarkan supaya emoji gabungan tetap utuh.
    private const INVISIBLE_CHARS = '/[\x{200B}\x{200C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{2069}\x{FEFF}]/u';

    // Batas panjang pesan, dibaca dari config/chatbot.php.
    public function maxLength(): int
    {
        return (int) config('chatbot.max_message_length', 500);
    }

    /**
     * Validasi payload POST /api/chatbot/messages lalu kembalikan data bersih.
     *
     * @return array{session_token: string, message: string}
     *
     * @throws ValidationException bila input tidak valid (dirender sebagai 422)
     */
    public function validate(array $input): array
    {
        $max = $this->maxLength();

        // Panjang dihitung dari teks yang diketik User (multibyte-aware),
        // sama dengan penghitung karakter di widget.
        $validated = Validator::make($input, [
            'session_token' => ['required', 'string'],
            'message' => ['required', 'string', "max:{$max}"],
        ], [
            'session_token.required' => 'Sesi chatbot tidak ditemukan. Muat ulang halaman lalu coba lagi.',
            'session_token.string' => 'Sesi chatbot tidak valid. Muat ulang halaman lalu coba lagi.',
            'message.required' => 'Pesan tidak boleh kosong.',
            'message.string' => 'Pesan harus berupa teks.',
            'message.max' => "Pesan maksimal {$max} karakter.",
        ])->validate();

        $message = $this->sanitize($validated['message']);

        // Pesan yang isinya hanya spasi, tag HTML, atau karakter tak terlihat
        // dianggap kosong setelah dibersihkan.
        if ($message === '') {
            throw ValidationException::withMessages([
                'message' => 'Pesan tidak boleh kosong.',
            ]);
        }

        return [
            'session_token' => $validated['session_token'],
            'message' => $message,
        ];
    }

    /**
     * Validasi payload POST /api/chatbot/messages/{id}/rating.
     *
     * @return array{session_token: string, rating: string}
     *
     * @throws ValidationException bila input tidak valid (dirender sebagai 422)
     */
    public function validateRating(array $input): array
    {
        return Validator::make($input, [
            'session_token' => ['required', 'string'],
            'rating' => ['required', 'string', Rule::in(['helpful', 'not_helpful'])],
        ], [
            'session_token.required' => 'Sesi chatbot tidak ditemukan. Muat ulang halaman lalu coba lagi.',
            'session_token.string' => 'Sesi chatbot tidak valid. Muat ulang halaman lalu coba lagi.',
            'rating.required' => 'Penilaian wajib diisi.',
            'rating.in' => 'Penilaian tidak valid.',
        ])->validate();
    }

    /**
     * Bersihkan teks masukan User.
     */
    public function sanitize(string $text): string
    {
        // 1. Buang byte UTF-8 rusak, lalu samakan bentuk Unicode (NFC) supaya
        //    huruf yang tampak sama juga sama saat dicari/dibandingkan.
        $text = mb_scrub($text, 'UTF-8');

        if (class_exists(Normalizer::class)) {
            $text = Normalizer::normalize($text, Normalizer::FORM_C) ?: $text;
        }

        // 2. Hapus blok berbahaya beserta isinya, lalu semua tag HTML dan komentar.
        //    Hanya pola yang benar-benar menyerupai tag yang dihapus, sehingga
        //    teks seperti "1 < 2" atau "<3" tetap utuh.
        $text = preg_replace('#<(script|style|iframe|object|embed|noscript)\b[^>]*>.*?</\1\s*>#is', ' ', $text) ?? '';
        $text = preg_replace('/<!--.*?-->/s', ' ', $text) ?? '';
        $text = preg_replace('#</?[a-z][a-z0-9-]*(\s[^<>]*)?/?>#i', ' ', $text) ?? '';

        // 3. Hapus karakter kontrol (kecuali baris baru & tab) dan karakter tak terlihat.
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? '';
        $text = preg_replace(self::INVISIBLE_CHARS, '', $text) ?? '';

        // 4. Rapikan spasi: spasi/tab beruntun jadi satu, maksimal satu baris kosong.
        $text = preg_replace('/[ \t\x{00A0}]+/u', ' ', $text) ?? '';
        $text = preg_replace('/ *\n */', "\n", $text) ?? '';
        $text = preg_replace('/\n{3,}/', "\n\n", $text) ?? '';

        return trim($text);
    }

    /**
     * Escape teks untuk ditampilkan sebagai HTML (jawaban model, riwayat).
     */
    public function escape(?string $text): string
    {
        return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}

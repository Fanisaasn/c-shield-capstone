<?php

namespace App\Services;

use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Models\DashboardSetting;
use App\Models\KnowledgeEntry;
use Illuminate\Support\Str;

/**
 * Alur percakapan chatbot anonim (PB002 task 18 & 19).
 *
 * Catatan: pencarian pengetahuan di sini masih berbasis kata kunci (LIKE).
 * Saat task RAG/embedding dikerjakan, method resolveAnswer() tinggal diganti
 * dengan retrieval vektor tanpa mengubah controller maupun format log.
 */
class ChatbotService
{
    // PB003: MessageGuard meng-escape semua teks yang dikirim ke widget.
    public function __construct(private readonly MessageGuard $guard) {}

    // Chatbot dianggap aktif kecuali setting dashboard_settings bernilai "0".
    public function isEnabled(): bool
    {
        return DashboardSetting::getValue(config('chatbot.enabled_setting_key'), '1') !== '0';
    }

    /**
     * Mulai sesi baru atau lanjutkan sesi lama.
     *
     * @return array{0: ChatSession, 1: string} sesi dan token asli untuk client
     */
    public function startSession(?string $rawToken = null): array
    {
        // Token dari client hanya dipakai untuk melanjutkan sesi yang sudah ada.
        if (is_string($rawToken) && $rawToken !== '') {
            $existing = $this->findSession($rawToken);

            if ($existing !== null) {
                return [$existing, $rawToken];
            }
        }

        // Token asli 64 karakter hex; database hanya menyimpan hash sha256-nya.
        $rawToken = bin2hex(random_bytes(32));

        $session = ChatSession::create([
            'session_token' => hash('sha256', $rawToken),
            'started_at' => now(),
            'last_activity_at' => now(),
        ]);

        return [$session, $rawToken];
    }

    // Cari sesi berdasarkan token asli; null bila token kosong/tidak dikenal.
    public function findSession(string $rawToken): ?ChatSession
    {
        if ($rawToken === '') {
            return null;
        }

        return ChatSession::query()->byRawToken($rawToken)->first();
    }

    // Data yang dikirim ke client pada endpoint init.
    public function sessionPayload(ChatSession $session, string $rawToken): array
    {
        return [
            'session_token' => $rawToken,
            'welcome_message' => config('chatbot.welcome_message'),
            'quick_replies' => $this->quickReplies(),
            'history' => $this->history($session),
        ];
    }

    // Quick reply diambil dari entri knowledge base yang aktif dan ditandai quick reply.
    public function quickReplies(): array
    {
        return KnowledgeEntry::query()
            ->where('is_quick_reply', true)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->limit((int) config('chatbot.quick_reply_limit'))
            ->get(['id', 'title'])
            ->map(fn (KnowledgeEntry $entry) => [
                'id' => $entry->id,
                'label' => $this->guard->escape($entry->title),
            ])
            ->all();
    }

    // Riwayat sesi, diurutkan dari pesan terlama ke terbaru.
    public function history(ChatSession $session): array
    {
        return $session->messages()
            ->latest('id')
            ->limit((int) config('chatbot.history_limit'))
            ->get()
            ->reverse()
            ->values()
            ->map(fn (ChatMessage $message) => $this->messagePayload($message))
            ->all();
    }

    /**
     * Simpan pertanyaan User, susun jawaban, lalu simpan jawaban bot.
     *
     * @return array{0: ChatMessage, 1: ChatMessage} pesan user dan pesan assistant
     */
    public function handleMessage(ChatSession $session, string $content): array
    {
        // Waktu mulai dipakai untuk mengisi response_time_ms pada jawaban bot.
        $startedAt = microtime(true);

        // 1. Simpan pertanyaan User lebih dulu agar tetap tercatat walau penyusunan jawaban gagal.
        $userMessage = $session->messages()->create([
            'role' => 'user',
            'content' => $content,
        ]);

        // 2. Susun jawaban beserta metadata intent/produk/sumber/fallback.
        $answer = $this->resolveAnswer($content);

        // 3. Simpan jawaban bot lengkap dengan durasi pemrosesan.
        $assistantMessage = $session->messages()->create([
            ...$answer,
            'role' => 'assistant',
            'response_time_ms' => (int) round((microtime(true) - $startedAt) * 1000),
        ]);

        // 4. Perbarui statistik sesi untuk analitik & retensi.
        $session->forceFill([
            'question_count' => $session->question_count + 1,
            'last_activity_at' => now(),
        ])->save();

        return [$userMessage, $assistantMessage];
    }

    // Format satu pesan untuk response API (dipakai juga oleh history).
    // Database menyimpan teks asli (sudah disanitasi); escape dilakukan saat keluar
    // sehingga jawaban model maupun riwayat aman ditampilkan sebagai HTML (anti-XSS).
    public function messagePayload(ChatMessage $message): array
    {
        return [
            'id' => $message->id,
            'role' => $message->role,
            'content' => $this->guard->escape($message->content),
            'intent' => $message->intent,
            'detected_product' => $message->detected_product,
            'sources' => $this->escapeSources($message->sources ?? []),
            'is_fallback' => (bool) $message->is_fallback,
            'response_time_ms' => $message->response_time_ms,
            'created_at' => $message->created_at?->toIso8601String(),
        ];
    }

    /**
     * Tentukan isi jawaban dan metadata yang disimpan ke chat_messages.
     *
     * @return array{content: string, intent: string, detected_product: ?string, sources: array, is_fallback: bool}
     */
    private function resolveAnswer(string $content): array
    {
        $intent = $this->detectIntent($content);
        $product = $this->detectProduct($content);

        // Pertanyaan di luar topik keamanan siber langsung dijawab dengan arahan topik.
        if ($intent === 'out_of_topic') {
            return [
                'content' => config('chatbot.out_of_topic_message'),
                'intent' => $intent,
                'detected_product' => $product,
                'sources' => [],
                'is_fallback' => true,
            ];
        }

        // Cari entri knowledge base yang relevan (sementara berbasis kata kunci).
        $entry = $this->findKnowledgeEntry($content);

        if ($entry !== null) {
            return [
                'content' => Str::limit($this->plainText($entry->content), 600),
                'intent' => $intent,
                'detected_product' => $product,
                'sources' => [[
                    'type' => 'knowledge_entry',
                    'id' => $entry->id,
                    'title' => $entry->title,
                    'url' => $entry->source_url,
                ]],
                'is_fallback' => false,
            ];
        }

        // Topik benar tetapi belum ada pengetahuan yang cocok.
        return [
            'content' => config('chatbot.fallback_message'),
            'intent' => $intent,
            'detected_product' => $product,
            'sources' => [],
            'is_fallback' => true,
        ];
    }

    // Klasifikasi intent sederhana: vulnerability / knowledge / out_of_topic.
    private function detectIntent(string $content): string
    {
        $text = Str::lower($content);

        $vulnerabilityKeywords = ['cve-', 'kerentanan', 'vulnerability', 'celah keamanan', 'patch', 'pembaruan keamanan'];

        // Produk yang dikenal juga menandakan pertanyaan kerentanan produk.
        if (Str::contains($text, $vulnerabilityKeywords) || $this->detectProduct($text) !== null) {
            return 'vulnerability';
        }

        $knowledgeKeywords = [
            'phishing', 'malware', 'ransomware', 'password', 'kata sandi', 'privasi',
            'data pribadi', 'penipuan', 'hacker', 'peretas', 'virus', 'keamanan', 'akun',
        ];

        if (Str::contains($text, $knowledgeKeywords)) {
            return 'knowledge';
        }

        return 'out_of_topic';
    }

    // Deteksi produk dari daftar kata kunci di config/chatbot.php.
    private function detectProduct(string $content): ?string
    {
        $text = Str::lower($content);

        foreach (config('chatbot.products', []) as $keyword => $name) {
            if (str_contains($text, $keyword)) {
                return $name;
            }
        }

        return null;
    }

    // Cari entri aktif yang judul/isi-nya memuat salah satu kata kunci pertanyaan.
    private function findKnowledgeEntry(string $content): ?KnowledgeEntry
    {
        $keywords = $this->keywords($content);

        if ($keywords === []) {
            return null;
        }

        return KnowledgeEntry::query()
            ->where('is_active', true)
            ->where(function ($query) use ($keywords) {
                foreach ($keywords as $keyword) {
                    $query->orWhere('title', 'like', "%{$keyword}%")
                        ->orWhere('content', 'like', "%{$keyword}%");
                }
            })
            ->orderBy('id')
            ->first();
    }

    // Ambil maksimal tiga kata bermakna (minimal 4 huruf, bukan kata umum).
    private function keywords(string $content): array
    {
        $stopwords = [
            'yang', 'dengan', 'untuk', 'adalah', 'apa', 'itu', 'saya', 'bisa',
            'bagaimana', 'cara', 'dan', 'atau', 'ini', 'kah', 'nya', 'dari',
            'pada', 'akan', 'tidak', 'juga', 'sudah', 'kalau', 'mengenali',
        ];

        // Hanya huruf/angka supaya tidak ada wildcard LIKE dari input pengguna.
        preg_match_all('/[a-z0-9]+/u', Str::lower($content), $matches);

        $keywords = array_values(array_unique(array_filter(
            $matches[0],
            fn (string $word) => strlen($word) >= 4 && ! in_array($word, $stopwords, true)
        )));

        return array_slice($keywords, 0, 3);
    }

    // Escape judul sumber; URL hanya diteruskan bila http(s) atau path relatif
    // (mencegah tautan javascript: / data:).
    private function escapeSources(array $sources): array
    {
        return array_map(function ($source) {
            if (! is_array($source)) {
                return $source;
            }

            if (isset($source['title'])) {
                $source['title'] = $this->guard->escape($source['title']);
            }

            if (isset($source['url']) && ! preg_match('#^(https?://|/(?!/))#i', (string) $source['url'])) {
                $source['url'] = null;
            }

            return $source;
        }, $sources);
    }

    // Bersihkan HTML dari konten knowledge base sebelum dikirim sebagai jawaban.
    private function plainText(string $content): string
    {
        return trim(strip_tags($content));
    }
}

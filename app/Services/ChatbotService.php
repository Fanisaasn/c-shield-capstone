<?php

namespace App\Services;

use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Models\DashboardSetting;
use App\Models\KnowledgeEntry;
use App\Services\Vulnerabilities\ProductDetector;
use App\Services\Vulnerabilities\VulnerabilityResponder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Alur percakapan chatbot anonim (PB002 task 18 & 19).
 *
 * PB004.1: jawaban pertanyaan keamanan siber disusun oleh CyberSecurityAgent
 * melalui Gemini. Retrieval knowledge base/embedding akan ditambahkan pada
 * PB005 tanpa mengubah controller maupun format log.
 *
 * PB004.3: bila AI gagal (error/timeout/kuota habis), ChatbotFallbackResponder
 * menyusun jawaban cadangan beserta tautan artikel/FAQ terkait.
 *
 * PB007: RetrievalService mencari bahan knowledge base yang relevan sebelum
 * model dipanggil. Bila bahan ditemukan, pertanyaan yang tidak cocok dengan
 * daftar kata kunci tetap dijawab (intent dipromosikan menjadi knowledge).
 * Tanpa bahan, chatbot menjawab "tidak tersedia" untuk topik keamanan atau
 * pesan out-of-topic untuk pertanyaan di luar topik.
 *
 * PB011: ProductDetector mendeteksi produk/teknologi (katalog + data
 * kerentanan hasil sync) untuk kolom detected_product dan intent vulnerability.
 * Pertanyaan kerentanan produk/CVE dijawab VulnerabilityResponder (ringkasan
 * Gemini dari data CISA KEV/NVD/BSSN) tanpa melewati retrieval RAG.
 */
class ChatbotService
{
    // PB003: MessageGuard meng-escape semua teks yang dikirim ke widget.
    // PB004.1: ChatbotAiResponder menyusun jawaban melalui Gemini.
    // PB004.3: ChatbotFallbackResponder menangani kegagalan AI.
    // PB007: RetrievalService menyiapkan bahan RAG.
    // PB011: ProductDetector mendeteksi produk yang ditanyakan.
    public function __construct(
        private readonly MessageGuard $guard,
        private readonly ChatbotAiResponder $ai,
        private readonly ChatbotFallbackResponder $fallback,
        private readonly RetrievalService $retrieval,
        private readonly ProductDetector $products,
        private readonly VulnerabilityResponder $vulnerabilities,
    ) {}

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

    // PB010: cari satu pesan berdasarkan ID untuk divalidasi kepemilikannya.
    public function findMessage(int $messageId): ?ChatMessage
    {
        return ChatMessage::query()->find($messageId);
    }

    // PB010: simpan atau ubah rating jawaban beserta waktu penilaian terakhir.
    public function rateMessage(ChatMessage $message, string $rating): ChatMessage
    {
        $message->forceFill([
            'rating' => $rating,
            'rated_at' => now(),
        ])->save();

        return $message;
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

    // PB009: quick reply hanya dari FAQ yang aktif dan ditandai is_quick_reply,
    // urut sort_order lalu id (scope KnowledgeEntry::quickReplies).
    public function quickReplies(): array
    {
        return KnowledgeEntry::query()
            ->quickReplies()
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
        //    ID pesan user dikirim agar tidak muncul dua kali sebagai konteks.
        $answer = $this->resolveAnswer($session, $content, $userMessage->id);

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
            'rating' => $message->rating,
            'response_time_ms' => $message->response_time_ms,
            'created_at' => $message->created_at?->toIso8601String(),
        ];
    }

    /**
     * Simpan penilaian pengguna (helpful / not_helpful) atas satu jawaban bot.
     * Penilaian boleh diubah; rated_at ikut diperbarui.
     */
    public function rateMessage(ChatMessage $message, string $rating): ChatMessage
    {
        $message->update([
            'rating' => $rating,
            'rated_at' => now(),
        ]);

        return $message;
    }

    /**
     * Query untuk retrieval RAG. Bila pesan adalah lanjutan dari percakapan
     * sebelumnya, pertanyaan user sebelumnya digabungkan agar topiknya tetap
     * terbawa; pertanyaan topik baru dibiarkan apa adanya.
     */
    private function retrievalQuery(ChatSession $session, string $content, ?int $excludeMessageId = null): string
    {
        if (! $this->isFollowUp($content)) {
            return $content;
        }

        $previousQuestions = $session->messages()
            ->where('role', 'user')
            ->when($excludeMessageId !== null, fn ($query) => $query->where('id', '!=', $excludeMessageId))
            ->latest('id')
            ->limit(2)
            ->pluck('content')
            ->reverse()
            ->map(fn (?string $question) => Str::limit(trim((string) $question), 200, ''))
            ->filter()
            ->values()
            ->all();

        if ($previousQuestions === []) {
            return $content;
        }

        return Str::limit(implode(' ', [...$previousQuestions, $content]), 500, '');
    }

    // Apakah pesan bergantung pada topik percakapan sebelumnya?
    private function isFollowUp(string $content): bool
    {
        $text = Str::lower($content);

        // "Apa itu X?" adalah pertanyaan definisi topik baru, bukan rujukan
        // ke percakapan sebelumnya, jadi "itu" pada pola ini diabaikan.
        $referentialText = preg_replace('/\b(?:apa|apakah)\s+itu\b/u', '', $text) ?? $text;

        // Akhiran "-nya" ("bagaimana mencegahnya?") dan kata rujukan lain.
        // "hanya", "punya", "tanya" bukan rujukan sehingga dikecualikan.
        $referential = preg_match('/(?<!\w)(?!(?:hanya|punya|tanya|pertanya)\b)\w{2,}nya\b/u', $referentialText) === 1
            || preg_match('/\b(itu|ini|tersebut|tadi|begitu|seperti itu|hal itu|hal tersebut|selain itu|bagaimana dengan|kalau|kalo|terus|lalu)\b/u', $referentialText) === 1;

        if ($referential) {
            return true;
        }

        // Pertanyaan pendek berbentuk tanya tanpa kata kunci topik/produk juga
        // dianggap lanjutan, misalnya "kenapa berbahaya?".
        $looksLikeQuestion = str_contains($content, '?')
            || preg_match('/^(apa|apakah|bagaimana|gimana|kenapa|mengapa|kapan|dimana|di mana|siapa|berapa|bisakah|bolehkah|jelaskan|sebutkan|berikan|contoh)\b/u', $text) === 1;

        return $looksLikeQuestion
            && Str::wordCount($content) <= 5
            && $this->detectIntent($content) === 'out_of_topic'
            && $this->detectProduct($content) === null;
    }

    /**
     * Tentukan isi jawaban dan metadata yang disimpan ke chat_messages.
     *
     * @return array{content: string, intent: string, detected_product: ?string, sources: array, is_fallback: bool}
     */
    private function resolveAnswer(ChatSession $session, string $content, ?int $excludeMessageId = null): array
    {
        $product = $this->detectProduct($content);
        $intent = $this->detectIntent($content, $product);

        // PB011: pertanyaan kerentanan produk/CVE dijawab dari data kerentanan.
        $vulnerability = $this->vulnerabilities->answer($content);

        if ($vulnerability !== null) {
            return $vulnerability;
        }

        // PB007: cari bahan lebih dulu, lalu putuskan out_of_topic. Urutan ini
        // membuat pertanyaan seperti "apakah aman memakai Wi-Fi publik?" tetap
        // dijawab dari knowledge base walau tidak memuat kata kunci intent.
        // Pertanyaan lanjutan ("bagaimana mencegahnya?") ikut membawa topik
        // pertanyaan sebelumnya agar bahan yang dicari tidak melenceng.
        try {
            $context = $this->retrieval->retrieve($this->retrievalQuery($session, $content, $excludeMessageId));
        } catch (\Throwable $e) {
            // Embedding/pencarian gagal. Pertanyaan yang jelas di luar topik
            // tidak perlu bahan, sedangkan pertanyaan keamanan memakai fallback.
            Log::warning('Chatbot retrieval gagal menyiapkan konteks.', [
                'session_id' => $session->id,
                'reason' => $this->fallback->reason($e),
                'exception' => $e::class,
            ]);

            if ($intent === 'out_of_topic') {
                return $this->outOfTopicAnswer($intent, $product);
            }

            return [
                ...$this->fallback->answer($content, $product),
                'intent' => $intent,
                'detected_product' => $product,
            ];
        }

        // Tidak ada bahan dengan skor di atas ambang.
        if ($context === []) {
            if ($intent === 'out_of_topic') {
                return $this->outOfTopicAnswer($intent, $product);
            }

            // Pertanyaan masih seputar keamanan siber tetapi belum ada bahan:
            // jawab "tidak tersedia" tanpa memanggil model.
            return [
                'content' => (string) config('chatbot.rag.no_context_message'),
                'intent' => $intent,
                'detected_product' => $product,
                'sources' => [],
                'is_fallback' => true,
            ];
        }

        // PB007: bahan relevan ditemukan, jadi pertanyaan yang tidak cocok
        // dengan daftar kata kunci tetap dijawab sebagai pertanyaan knowledge.
        if ($intent === 'out_of_topic') {
            $intent = 'knowledge';
        }

        try {
            $answer = $this->ai->answer($session, $content, $excludeMessageId, $context);
        } catch (\Throwable $e) {
            // PB004.3: error, timeout, rate limit, atau kuota habis dijawab
            // dengan pesan cadangan + tautan artikel/FAQ terkait.
            Log::warning('Chatbot AI gagal menyusun jawaban.', [
                'session_id' => $session->id,
                'reason' => $this->fallback->reason($e),
                'exception' => $e::class,
            ]);

            return [
                ...$this->fallback->answer($content, $product),
                'intent' => $intent,
                'detected_product' => $product,
            ];
        }

        // Model tidak mengembalikan teks: tetap beri jawaban cadangan yang aman.
        if ($answer['content'] === '') {
            Log::warning('Chatbot AI mengembalikan jawaban kosong.', [
                'session_id' => $session->id,
            ]);

            return [
                ...$this->fallback->answer($content, $product),
                'intent' => $intent,
                'detected_product' => $product,
            ];
        }

        return [
            'content' => $answer['content'],
            'intent' => $intent,
            'detected_product' => $product,
            'sources' => $answer['sources'],
            'is_fallback' => $answer['is_fallback'],
        ];
    }

    // Jawaban untuk pertanyaan yang jelas di luar topik keamanan siber.
    private function outOfTopicAnswer(string $intent, ?string $product): array
    {
        return [
            'content' => (string) config('chatbot.out_of_topic_message'),
            'intent' => $intent,
            'detected_product' => $product,
            'sources' => [],
            'is_fallback' => true,
        ];
    }

    // Klasifikasi intent sederhana: vulnerability / knowledge / out_of_topic.
    private function detectIntent(string $content, ?string $product = null): string
    {
        $text = Str::lower($content);

        $vulnerabilityKeywords = ['cve-', 'kerentanan', 'vulnerability', 'celah keamanan', 'patch', 'pembaruan keamanan'];

        // Produk yang dikenal juga menandakan pertanyaan kerentanan produk.
        if (Str::contains($text, $vulnerabilityKeywords) || $product !== null) {
            return 'vulnerability';
        }

        // PB007: daftar diperluas agar label intent lebih akurat. Keputusan
        // menjawab tetap memakai hasil retrieval, bukan daftar kata kunci ini.
        $knowledgeKeywords = [
            'phishing', 'phising', 'malware', 'ransomware', 'trojan', 'spyware', 'virus',
            'password', 'kata sandi', 'sandi', 'otp', 'autentikasi', 'verifikasi',
            'privasi', 'data pribadi', 'kebocoran data', 'enkripsi',
            'penipuan', 'scam', 'hacker', 'peretas', 'peretasan',
            'keamanan', 'akun', 'email', 'surel', 'tautan', 'link',
            'wifi', 'wi-fi', 'sql injection', 'xss', 'ddos', 'firewall',
        ];

        if (Str::contains($text, $knowledgeKeywords)) {
            return 'knowledge';
        }

        return 'out_of_topic';
    }

    // PB011: produk/teknologi dari katalog config/vulnerabilities.php atau
    // nama produk pada data kerentanan, dicocokkan per kata utuh.
    private function detectProduct(string $content): ?string
    {
        $name = $this->products->detect($content)['name'] ?? null;

        // Kolom detected_product maksimal 100 karakter.
        return $name !== null ? Str::limit($name, 100, '') : null;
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
}

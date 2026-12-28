<?php

namespace App\Services;

use App\Models\ChatMessage;
use App\Models\ChatSession;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriodImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * PB014: agregasi statistik penggunaan chatbot untuk admin.
 *
 * Hanya menghasilkan angka ringkasan; isi pesan dan token sesi tidak ikut
 * dikembalikan. Semua angka dibatasi pada rentang tanggal (inklusif).
 */
class ChatbotStatsService
{
    public const TOP_PRODUCTS_LIMIT = 10;

    public function summary(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $from = $from->startOfDay();
        $to = $to->endOfDay();

        $perDay = $this->questionsPerDay($from, $to);

        return [
            'period' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
            ],
            'sessions' => $this->sessions($from, $to),
            'total_questions' => array_sum(array_column($perDay, 'total')),
            'questions_per_day' => $perDay,
            'top_products' => $this->topProducts($from, $to),
            'topics' => $this->topics($from, $to),
            'fallback_answers' => $this->messages('assistant', $from, $to)->where('is_fallback', true)->count(),
            'rating' => $this->rating($from, $to),
        ];
    }

    // Sesi dibuat saat widget dibuka, jadi sesi yang benar-benar bertanya
    // dihitung terpisah ("active").
    private function sessions(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return [
            'total' => ChatSession::query()->whereBetween('started_at', [$from, $to])->count(),
            'active' => $this->messages('user', $from, $to)->distinct()->count('chat_session_id'),
        ];
    }

    // Hari tanpa pertanyaan tetap dikirim dengan total 0 agar grafik tidak bolong.
    private function questionsPerDay(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $totals = $this->messages('user', $from, $to)
            ->selectRaw('DATE(created_at) as day, COUNT(*) as total')
            ->groupBy('day')
            ->pluck('total', 'day');

        $days = [];

        foreach (CarbonPeriodImmutable::create($from, $to->startOfDay()) as $date) {
            $day = $date->toDateString();
            $days[] = ['date' => $day, 'total' => (int) ($totals[$day] ?? 0)];
        }

        return $days;
    }

    // detected_product disimpan pada jawaban bot, satu jawaban per pertanyaan.
    private function topProducts(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return $this->messages('assistant', $from, $to)
            ->whereNotNull('detected_product')
            ->where('detected_product', '!=', '')
            ->selectRaw('detected_product, COUNT(*) as total')
            ->groupBy('detected_product')
            ->orderByDesc('total')
            ->orderBy('detected_product')
            ->limit(self::TOP_PRODUCTS_LIMIT)
            ->toBase()
            ->get()
            ->map(fn (object $row) => [
                'product' => $row->detected_product,
                'total' => (int) $row->total,
            ])
            ->all();
    }

    // Topik = intent jawaban (knowledge / vulnerability / out_of_topic / ...).
    private function topics(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return $this->messages('assistant', $from, $to)
            ->whereNotNull('intent')
            ->selectRaw('intent, COUNT(*) as total')
            ->groupBy('intent')
            ->orderByDesc('total')
            ->orderBy('intent')
            ->toBase()
            ->get()
            ->map(fn (object $row) => [
                'topic' => $row->intent,
                'total' => (int) $row->total,
            ])
            ->all();
    }

    // Rentang mengikuti tanggal jawaban dibuat, bukan tanggal dinilai.
    // Persentase null berarti belum ada data, berbeda dari 0%.
    // Widget tidak menampilkan tombol rating pada jawaban fallback, jadi jawaban
    // itu tidak dihitung sebagai "belum dinilai".
    private function rating(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $unrated = $this->messages('assistant', $from, $to)
            ->where('is_fallback', false)
            ->whereNull('rating')
            ->count();
        $totals = $this->messages('assistant', $from, $to)
            ->whereIn('rating', ChatMessage::RATINGS)
            ->selectRaw('rating, COUNT(*) as total')
            ->groupBy('rating')
            ->pluck('total', 'rating');

        $helpful = (int) ($totals['helpful'] ?? 0);
        $notHelpful = (int) ($totals['not_helpful'] ?? 0);
        $rated = $helpful + $notHelpful;

        return [
            'helpful' => $helpful,
            'not_helpful' => $notHelpful,
            'unrated' => $unrated,
            'helpful_percentage' => $rated > 0 ? round($helpful / $rated * 100, 1) : null,
        ];
    }

    private function messages(string $role, CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return ChatMessage::query()
            ->where('role', $role)
            ->whereBetween('created_at', [$from, $to]);
    }
}

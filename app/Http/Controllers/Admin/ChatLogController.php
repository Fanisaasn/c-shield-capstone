<?php

namespace App\Http\Controllers\Admin;
use App\Http\Controllers\Controller;
use App\Models\ChatMessage;
use App\Models\DashboardSetting;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * PB014 (UI): halaman Log & Analitik chatbot.
 *
 * - Diagram statistik dimuat di browser dari GET /admin/chatbot/stats.
 * - Daftar log percakapan anonim + filter tanggal/rating.
 * - Toggle aktif/nonaktif chatbot disimpan di dashboard_settings
 *   dengan key chatbot_enabled.
 */
class ChatLogController extends Controller
{
    private const SETTING_KEY = 'chatbot_enabled';

    public function index(Request $request)
    {
        $filters = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'rating' => ['nullable', 'in:helpful,not_helpful,none'],
        ], [
            'to.after_or_equal' => 'Tanggal akhir tidak boleh sebelum tanggal awal.',
        ]);

        $rating = $filters['rating'] ?? null;

        $logs = ChatMessage::query()
            ->where('chat_messages.role', 'assistant')
            ->when($filters['from'] ?? null, fn ($q, $d) => $q->whereDate('chat_messages.created_at', '>=', $d))
            ->when($filters['to'] ?? null, fn ($q, $d) => $q->whereDate('chat_messages.created_at', '<=', $d))
            ->when(in_array($rating, ['helpful', 'not_helpful'], true), fn ($q) => $q->where('chat_messages.rating', $rating))
            ->when($rating === 'none', fn ($q) => $q->whereNull('chat_messages.rating'))
            ->select('chat_messages.*')
            // Pertanyaan = pesan user terakhir pada sesi yang sama sebelum jawaban ini.
            ->addSelect([
                'question' => DB::table('chat_messages as q')
                    ->select('q.content')
                    ->whereColumn('q.chat_session_id', 'chat_messages.chat_session_id')
                    ->where('q.role', 'user')
                    ->whereColumn('q.id', '<', 'chat_messages.id')
                    ->orderByDesc('q.id')
                    ->limit(1),
            ])
            ->latest('chat_messages.id')
            ->paginate(15)
            ->withQueryString();

        return view('admin.chatbot.analytics.index', [
            'logs' => $logs,
            'enabled' => $this->enabled(),
            'from' => $filters['from'] ?? null,
            'to' => $filters['to'] ?? null,
            'rating' => $rating,
        ]);
    }

    public function toggle(): RedirectResponse
    {
        $enabled = ! $this->enabled();

        DashboardSetting::setValue(
            self::SETTING_KEY,
            $enabled ? '1' : '0'
        );

        return back()->with('success', $enabled
            ? 'Chatbot diaktifkan. Widget di portal kembali tampil.'
            : 'Chatbot dinonaktifkan. Widget di portal menampilkan pesan bahwa chatbot sedang tidak tersedia.');
    }

    /** Belum pernah diatur = aktif. */
    private function enabled(): bool
    {
        return DashboardSetting::getValue(self::SETTING_KEY, '1') !== '0';
    }
}

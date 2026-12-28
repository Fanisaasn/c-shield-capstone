<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\ChatbotStatsService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * PB014: GET /admin/chatbot/stats, statistik penggunaan chatbot (JSON).
 *
 * Query opsional: from & to (YYYY-MM-DD). Bawaan: 30 hari terakhir.
 */
class ChatbotStatsController extends Controller
{
    private const DEFAULT_DAYS = 30;

    private const MAX_DAYS = 366;

    public function __invoke(Request $request, ChatbotStatsService $stats): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ], [
            'date_format' => 'Tanggal harus berformat YYYY-MM-DD.',
        ]);

        $to = CarbonImmutable::parse($validated['to'] ?? 'today');
        $from = isset($validated['from'])
            ? CarbonImmutable::parse($validated['from'])
            : $to->subDays(self::DEFAULT_DAYS - 1);

        if ($from->greaterThan($to)) {
            throw ValidationException::withMessages([
                'from' => 'Tanggal awal tidak boleh melewati tanggal akhir.',
            ]);
        }

        // Satu baris dikirim per hari, jadi rentangnya perlu dibatasi.
        if ($from->diffInDays($to) >= self::MAX_DAYS) {
            throw ValidationException::withMessages([
                'from' => 'Rentang tanggal maksimal '.self::MAX_DAYS.' hari.',
            ]);
        }

        return response()->json([
            'success' => true,
            'data' => $stats->summary($from, $to),
        ]);
    }
}

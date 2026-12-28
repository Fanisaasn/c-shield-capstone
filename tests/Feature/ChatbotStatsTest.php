<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\ChatMessage;
use App\Models\ChatSession;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * PB014: endpoint statistik GET /admin/chatbot/stats.
 */
class ChatbotStatsTest extends TestCase
{
    use DatabaseTransactions;

    private const URL = '/admin/chatbot/stats';

    protected function setUp(): void
    {
        parent::setUp();

        // Dibersihkan di dalam transaksi agar data lokal tidak ikut terhitung.
        ChatMessage::query()->delete();
        ChatSession::query()->delete();

        $this->travelTo(CarbonImmutable::parse('2026-12-28 10:00:00'));
    }

    private function actingAsAdmin(): static
    {
        $admin = Admin::first() ?? Admin::create([
            'name' => 'Admin Uji',
            'email' => 'admin-pb014@test.com',
            'password' => bcrypt('password'),
        ]);

        return $this->actingAs($admin, 'admin');
    }

    private function chatSession(string $startedAt): ChatSession
    {
        return ChatSession::create([
            'session_token' => hash('sha256', uniqid('', true)),
            'started_at' => $startedAt,
            'last_activity_at' => $startedAt,
        ]);
    }

    // Simpan sepasang pertanyaan + jawaban seperti ChatbotService.
    private function ask(ChatSession $session, string $at, array $answer = []): void
    {
        foreach ([
            ['role' => 'user', 'content' => 'Pertanyaan rahasia'],
            ['role' => 'assistant', 'content' => 'Jawaban rahasia', 'intent' => 'knowledge', ...$answer],
        ] as $attributes) {
            $message = $session->messages()->make($attributes);
            $message->created_at = $at;
            $message->save();
        }
    }

    public function test_tamu_ditolak(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $this->get(self::URL)->assertRedirect(route('admin.login'));
    }

    public function test_tanpa_data_mengembalikan_nol_untuk_30_hari(): void
    {
        $this->actingAsAdmin()->getJson(self::URL)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.period', ['from' => '2026-11-29', 'to' => '2026-12-28'])
            ->assertJsonPath('data.sessions', ['total' => 0, 'active' => 0])
            ->assertJsonPath('data.total_questions', 0)
            ->assertJsonCount(30, 'data.questions_per_day')
            ->assertJsonPath('data.top_products', [])
            ->assertJsonPath('data.topics', [])
            ->assertJsonPath('data.fallback_answers', 0)
            ->assertJsonPath('data.rating.helpful_percentage', null);
    }

    public function test_agregasi_sesuai_rentang_tanggal(): void
    {
        $a = $this->chatSession('2026-12-25 08:00:00');
        $b = $this->chatSession('2026-12-27 08:00:00');
        $this->chatSession('2026-12-27 09:00:00'); // hanya membuka widget
        $old = $this->chatSession('2026-12-24 23:59:59');

        // Tepat di batas awal dan akhir rentang: ikut dihitung.
        $this->ask($a, '2026-12-25 00:00:00', ['intent' => 'vulnerability', 'detected_product' => 'WordPress', 'rating' => 'helpful']);
        $this->ask($b, '2026-12-27 23:59:59', ['intent' => 'vulnerability', 'detected_product' => 'WordPress', 'rating' => 'helpful']);
        $this->ask($b, '2026-12-27 08:05:00', ['intent' => 'vulnerability', 'detected_product' => 'Chrome', 'rating' => 'not_helpful']);
        $this->ask($b, '2026-12-27 08:06:00');
        // Fallback tidak bisa dinilai: masuk fallback_answers, bukan unrated.
        $this->ask($b, '2026-12-27 08:07:00', ['intent' => 'out_of_topic', 'is_fallback' => true]);

        // Di luar rentang: tidak dihitung.
        $this->ask($old, '2026-12-24 23:59:59', ['detected_product' => 'Windows', 'rating' => 'not_helpful']);
        $this->ask($b, '2026-12-28 00:00:00', ['detected_product' => 'Windows', 'rating' => 'not_helpful']);
        $this->ask($b, '2026-12-28 00:01:00', ['is_fallback' => true]);

        $this->actingAsAdmin()->getJson(self::URL.'?from=2026-12-25&to=2026-12-27')
            ->assertOk()
            ->assertExactJson([
                'success' => true,
                'data' => [
                    'period' => ['from' => '2026-12-25', 'to' => '2026-12-27'],
                    'sessions' => ['total' => 3, 'active' => 2],
                    'total_questions' => 5,
                    'questions_per_day' => [
                        ['date' => '2026-12-25', 'total' => 1],
                        ['date' => '2026-12-26', 'total' => 0],
                        ['date' => '2026-12-27', 'total' => 4],
                    ],
                    'top_products' => [
                        ['product' => 'WordPress', 'total' => 2],
                        ['product' => 'Chrome', 'total' => 1],
                    ],
                    'topics' => [
                        ['topic' => 'vulnerability', 'total' => 3],
                        ['topic' => 'knowledge', 'total' => 1],
                        ['topic' => 'out_of_topic', 'total' => 1],
                    ],
                    'fallback_answers' => 1,
                    'rating' => [
                        'helpful' => 2,
                        'not_helpful' => 1,
                        'unrated' => 1,
                        'helpful_percentage' => 66.7,
                    ],
                ],
            ]);
    }

    public function test_produk_terpopuler_dibatasi_sepuluh(): void
    {
        $session = $this->chatSession('2026-12-28 08:00:00');

        foreach (range(1, 12) as $i) {
            $this->ask($session, '2026-12-28 08:00:00', ['detected_product' => "Produk {$i}"]);
        }

        $this->actingAsAdmin()->getJson(self::URL)
            ->assertOk()
            ->assertJsonCount(10, 'data.top_products');
    }

    public function test_hanya_to_memakai_30_hari_sebelumnya(): void
    {
        $this->actingAsAdmin()->getJson(self::URL.'?to=2026-11-30')
            ->assertOk()
            ->assertJsonPath('data.period', ['from' => '2026-11-01', 'to' => '2026-11-30']);
    }

    public function test_tanggal_tidak_valid_ditolak_422(): void
    {
        $this->actingAsAdmin();

        $this->getJson(self::URL.'?from=28-12-2026')->assertJsonValidationErrors('from');
        $this->getJson(self::URL.'?to=2026-02-31')->assertJsonValidationErrors('to');
        $this->getJson(self::URL.'?from=2026-12-28&to=2026-12-27')->assertJsonValidationErrors('from');
    }

    public function test_rentang_maksimal_366_hari(): void
    {
        $this->actingAsAdmin();

        $this->getJson(self::URL.'?from=2025-12-28&to=2026-12-28')
            ->assertOk()
            ->assertJsonCount(366, 'data.questions_per_day');
        $this->getJson(self::URL.'?from=2025-12-27&to=2026-12-28')->assertJsonValidationErrors('from');
    }
}

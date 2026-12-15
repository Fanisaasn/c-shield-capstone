<?php

namespace Tests\Feature;

use App\Jobs\IndexKnowledgeEntryJob;
use App\Models\DashboardSetting;
use App\Models\KnowledgeEntry;
use Database\Seeders\KnowledgeBaseSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * PB009: seeder konten knowledge base & FAQ awal.
 * Antrean di-fake agar pengindeksan (Gemini embedding) tidak dijalankan.
 */
class KnowledgeBaseSeederTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        KnowledgeEntry::query()->delete();
        // Pastikan chatbot aktif agar endpoint init bisa diuji.
        DashboardSetting::where('key', 'chatbot_enabled')->delete();
        Queue::fake();
    }

    public function test_seeder_membuat_faq_awal_dan_mengantrekan_pengindeksan(): void
    {
        $this->seed(KnowledgeBaseSeeder::class);

        $faqs = KnowledgeEntry::where('type', 'faq')->get();

        $this->assertCount(count(KnowledgeBaseSeeder::FAQS), $faqs);
        $this->assertTrue($faqs->every(fn (KnowledgeEntry $faq) => $faq->is_active
            && $faq->source_type === 'manual'
            && $faq->index_status === KnowledgeEntry::STATUS_PENDING));

        Queue::assertPushed(IndexKnowledgeEntryJob::class, fn (IndexKnowledgeEntryJob $job) => $faqs->contains('id', $job->entryId));
    }

    public function test_quick_reply_seeder_muat_di_widget(): void
    {
        $this->seed(KnowledgeBaseSeeder::class);

        $quickReplies = KnowledgeEntry::query()->quickReplies()->pluck('title')->all();
        $expected = array_column(array_filter(KnowledgeBaseSeeder::FAQS, fn (array $faq) => $faq['is_quick_reply']), 'title');

        $this->assertSame(array_values($expected), $quickReplies);
        $this->assertNotEmpty($quickReplies);
        $this->assertLessThanOrEqual((int) config('chatbot.quick_reply_limit'), count($quickReplies));
        $this->assertSame(
            array_slice($expected, 0, (int) config('chatbot.quick_reply_limit')),
            array_column($this->getJson('/api/chatbot/init')->json('data.quick_replies'), 'label'),
        );
    }

    public function test_seeder_aman_dijalankan_berulang(): void
    {
        $this->seed(KnowledgeBaseSeeder::class);
        $count = KnowledgeEntry::count();

        Queue::fake();
        $this->seed(KnowledgeBaseSeeder::class);

        // Tidak ada entri ganda, dan entri yang tidak berubah tidak diindeks ulang.
        $this->assertSame($count, KnowledgeEntry::count());
        Queue::assertNothingPushed();
    }

    public function test_seeder_memperbarui_faq_yang_sudah_ada(): void
    {
        $faq = KnowledgeBaseSeeder::FAQS[0];
        $old = KnowledgeEntry::create([
            'title' => $faq['title'],
            'content' => 'Isi lama',
            'type' => 'faq',
            'is_quick_reply' => false,
            'index_status' => KnowledgeEntry::STATUS_INDEXED,
        ]);

        $this->seed(KnowledgeBaseSeeder::class);

        $old->refresh();
        $this->assertSame($faq['content'], $old->content);
        $this->assertTrue($old->is_quick_reply);
        $this->assertSame(KnowledgeEntry::STATUS_PENDING, $old->index_status);
        $this->assertSame(1, KnowledgeEntry::where('type', 'faq')->where('title', $faq['title'])->count());
    }
}

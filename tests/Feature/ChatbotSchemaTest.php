<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Struktur 6 tabel chatbot sesuai SDD 4.2 (tabel 18-23).
 */
class ChatbotSchemaTest extends TestCase
{
    use DatabaseTransactions;

    public function test_chatbot_tables_have_the_columns_from_the_sdd(): void
    {
        $tables = [
            'chat_sessions' => ['id', 'session_token', 'question_count', 'started_at', 'last_activity_at', 'created_at', 'updated_at'],
            'chat_messages' => ['id', 'chat_session_id', 'role', 'content', 'intent', 'detected_product', 'sources', 'is_fallback', 'rating', 'rated_at', 'response_time_ms', 'created_at', 'updated_at'],
            'knowledge_entries' => ['id', 'title', 'content', 'type', 'source_type', 'source_id', 'source_url', 'is_quick_reply', 'is_active', 'sort_order', 'index_status', 'index_error', 'indexed_at', 'created_at', 'updated_at'],
            'knowledge_chunks' => ['id', 'knowledge_entry_id', 'chunk_index', 'content', 'token_count', 'embedding', 'embedding_model', 'created_at', 'updated_at'],
            'vulnerabilities' => ['id', 'cve_id', 'title', 'vendor', 'product', 'description', 'severity', 'cvss_score', 'published_date', 'recommendation', 'source', 'source_url', 'synced_at', 'created_at', 'updated_at'],
            'vulnerability_sync_logs' => ['id', 'source', 'status', 'records_added', 'records_updated', 'message', 'started_at', 'finished_at', 'created_at', 'updated_at'],
        ];

        foreach ($tables as $table => $columns) {
            $this->assertTrue(Schema::hasTable($table), "Tabel {$table} belum ada.");
            $this->assertTrue(Schema::hasColumns($table, $columns), "Kolom tabel {$table} tidak sesuai SDD.");
        }
    }

    public function test_deleting_a_session_deletes_its_messages(): void
    {
        $sessionId = DB::table('chat_sessions')->insertGetId(['session_token' => hash('sha256', 'uji-sesi')]);
        DB::table('chat_messages')->insert(['chat_session_id' => $sessionId, 'role' => 'user', 'content' => 'Apa itu phishing?']);

        DB::table('chat_sessions')->where('id', $sessionId)->delete();

        $this->assertSame(0, DB::table('chat_messages')->where('chat_session_id', $sessionId)->count());
    }

    public function test_deleting_an_entry_deletes_its_chunks(): void
    {
        $entryId = DB::table('knowledge_entries')->insertGetId(['title' => 'Phishing', 'content' => 'Isi entri.']);
        DB::table('knowledge_chunks')->insert([
            'knowledge_entry_id' => $entryId, 'chunk_index' => 0, 'content' => 'Isi entri.',
            'embedding' => json_encode([0.1, 0.2]), 'embedding_model' => 'gemini-embedding-2',
        ]);

        DB::table('knowledge_entries')->where('id', $entryId)->delete();

        $this->assertSame(0, DB::table('knowledge_chunks')->where('knowledge_entry_id', $entryId)->count());
    }

    public function test_session_token_is_unique(): void
    {
        DB::table('chat_sessions')->insert(['session_token' => 'token-sama']);

        $this->expectException(QueryException::class);
        DB::table('chat_sessions')->insert(['session_token' => 'token-sama']);
    }

    public function test_cve_is_unique_per_source(): void
    {
        $row = ['cve_id' => 'CVE-2026-0001', 'title' => 'Uji', 'product' => 'PHP', 'source' => 'cisa_kev'];
        DB::table('vulnerabilities')->insert($row);
        DB::table('vulnerabilities')->insert([...$row, 'source' => 'nvd']); // sumber lain boleh

        $this->expectException(QueryException::class);
        DB::table('vulnerabilities')->insert($row);
    }

    public function test_new_rows_get_the_default_values(): void
    {
        $entry = DB::table('knowledge_entries')->find(
            DB::table('knowledge_entries')->insertGetId(['title' => 'FAQ', 'content' => 'Isi.'])
        );
        $this->assertSame('content', $entry->type);
        $this->assertSame('manual', $entry->source_type);
        $this->assertSame('pending', $entry->index_status);

        $log = DB::table('vulnerability_sync_logs')->find(
            DB::table('vulnerability_sync_logs')->insertGetId(['source' => 'cisa_kev'])
        );
        $this->assertSame('running', $log->status);
        $this->assertNotNull($log->started_at);
    }
}

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SDD 4.2 tabel 20: entri knowledge base (konten impor dan FAQ manual).
 *
 * index_status dan index_error menyimpan "status indeks" pada SDD 3.2.19
 * (entri yang embedding-nya gagal ditandai gagal dan tidak dipakai sebagai
 * bahan jawaban). Kolom ini dipakai model KnowledgeEntry.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('knowledge_entries', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->longText('content');
            $table->string('type', 10)->default('content'); // content / faq
            $table->string('source_type', 30)->default('manual'); // article / learning_material / flyer / manual
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('source_url', 500)->nullable();
            $table->boolean('is_quick_reply')->default(false);
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->string('index_status', 20)->default('pending'); // pending / indexed / failed
            $table->text('index_error')->nullable();
            $table->timestamp('indexed_at')->nullable();
            $table->timestamps();

            $table->index(['source_type', 'source_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('knowledge_entries');
    }
};

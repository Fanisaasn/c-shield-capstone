<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SDD 4.2 tabel 19: log pesan chatbot (pertanyaan User dan jawaban) beserta
 * intent, produk terdeteksi, sumber, status fallback, dan rating.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chat_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('chat_session_id')->constrained()->cascadeOnDelete();
            $table->string('role', 10); // user / assistant
            $table->text('content');
            $table->string('intent', 20)->nullable(); // knowledge / vulnerability / out_of_topic / fallback
            $table->string('detected_product', 100)->nullable();
            $table->json('sources')->nullable();
            $table->boolean('is_fallback')->default(false);
            $table->string('rating', 20)->nullable(); // helpful / not_helpful
            $table->dateTime('rated_at')->nullable();
            $table->unsignedInteger('response_time_ms')->nullable();
            $table->timestamps();

            // Analitik dan filter log (SDD 4.2 dan 3.2.21).
            $table->index('created_at');
            $table->index('rating');
            $table->index('detected_product');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_messages');
    }
};

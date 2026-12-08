<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tabel sesi web Laravel (SESSION_DRIVER=database): dipakai login admin
 * dan semua halaman web. Bawaan Laravel tabel ini ada di migration users
 * yang sudah dihapus, sehingga perlu dibuat terpisah.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Lewati bila tabel sudah ada (mis. di database lama anggota tim).
        if (Schema::hasTable('sessions')) {
            return;
        }

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sessions');
    }
};

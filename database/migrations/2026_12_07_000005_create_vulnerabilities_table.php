<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SDD 4.2 tabel 22: data kerentanan dari CISA KEV / NVD dan peringatan BSSN
 * yang diinput manual. cve_id boleh kosong untuk peringatan BSSN tanpa CVE.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vulnerabilities', function (Blueprint $table) {
            $table->id();
            $table->string('cve_id', 30)->nullable();
            $table->string('title');
            $table->string('vendor', 150)->nullable();
            $table->string('product', 150);
            $table->text('description')->nullable();
            $table->string('severity', 20)->default('Unknown'); // Critical / High / Medium / Low / Unknown
            $table->decimal('cvss_score', 3, 1)->nullable();
            $table->date('published_date')->nullable();
            $table->text('recommendation')->nullable();
            $table->string('source', 20); // cisa_kev / nvd / bssn
            $table->string('source_url', 500)->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique(['source', 'cve_id']);
            $table->index('product');
            $table->index('vendor');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vulnerabilities');
    }
};

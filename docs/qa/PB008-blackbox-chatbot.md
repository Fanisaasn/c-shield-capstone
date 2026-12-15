# PB008 – Black Box & Unit Test Alur Tanya-Jawab Chatbot (PB006–PB010)

| | |
|---|---|
| **Penguji** | Fanisa (QA) |
| **Lingkup** | Widget chatbot, `GET /api/chatbot/init`, `POST /api/chatbot/messages` |
| **Teknik** | Equivalence partitioning, boundary value analysis, state transition (siklus sesi), error guessing |
| **Test otomatis** | `tests/Feature/ChatbotQaFlowTest.php` (+ suite chatbot yang sudah ada) |
| **Menjalankan** | `php artisan test --filter="Chatbot\|Knowledge"` (butuh PHP ≥ 8.3) |

Keterangan status: **Lulus** · **Gagal** · **Belum diuji** · **Tertunda** (fitur belum ada).

---

## A. Pengujian API (otomatis)

Hasil diambil dari `ChatbotQaFlowTest` pada 15-12-2026: 20 lulus, 1 incomplete.

| ID | Fitur | Skenario | Input / Langkah | Hasil yang diharapkan | Status |
|---|---|---|---|---|---|
| TC-01 | Quick reply (PB006) | Klik quick reply dari init | `init` → kirim `label` quick reply | 200, jawaban assistant, `is_fallback=false`; init berisi `welcome_message` & `quick_replies` | Lulus |
| TC-02 | RAG + sumber (PB007/PB008) | Pertanyaan yang ada di knowledge base | "Apa itu phishing?" | `intent=knowledge`, jawaban memuat sitasi `[1]`, `sources[]` berisi `type,id,title,url` | Lulus |
| TC-03 | RAG | Bahan ada tetapi tidak memuat jawaban | Model membalas `TIDAK_TERSEDIA` | Pesan baku "tidak tersedia", `sources=[]`, `is_fallback=true` | Lulus |
| TC-04 | Di luar topik (PB009) | Pertanyaan non-keamanan | "Resep nasi goreng yang enak?" | `intent=out_of_topic`, pesan khusus topik, AI **tidak** dipanggil | Lulus |
| TC-05 | Tanpa bahan | Topik keamanan tapi tidak ada di KB | "Bagaimana cara kerja ransomware terbaru?" | Pesan "tidak tersedia", AI **tidak** dipanggil | Lulus |
| TC-06 | Fallback (PB004.3) | AI error/timeout/kuota habis | Agent melempar exception | 200, pesan cadangan + tautan artikel/FAQ, pertanyaan User tetap tersimpan | Lulus |
| TC-07 | Riwayat sesi (PB008) | Pertanyaan lanjutan | Q1 "Apa itu phishing?" → Q2 "Bagaimana cara mencegahnya?" | Model menerima Q1+jawabannya sebagai konteks; `question_count=2` | Lulus |
| TC-08 | Riwayat sesi | Muat ulang widget / pindah halaman | `init?session_token=<token lama>` | Token sama, riwayat 4 pesan berurutan user/assistant, sumber ikut tersimpan | Lulus |
| TC-09 | Riwayat sesi | Isolasi antarsesi | Sesi A bertanya, sesi B baru bertanya | Riwayat B kosong; model untuk B tidak menerima riwayat A | Lulus |
| TC-10 | Sesi berakhir | Kirim pesan setelah sesi dihapus server | POST dengan token lama → `init` | 404 "Sesi chatbot tidak ditemukan atau sudah berakhir."; init memberi token baru & riwayat kosong | Lulus |
| TC-11a | Validasi 422 | Pesan kosong | `""` | 422 "Pesan tidak boleh kosong." | Lulus |
| TC-11b | Validasi 422 | Hanya spasi | `"     "` | 422 "Pesan tidak boleh kosong." | Lulus |
| TC-11c | Validasi 422 | Hanya tag HTML/script | `<b></b><script>…</script>` | 422 "Pesan tidak boleh kosong." | Lulus |
| TC-11d | Validasi 422 (BVA) | Melebihi batas | 501 karakter | 422 "Pesan maksimal 500 karakter." | Lulus |
| TC-11e | Validasi 422 | Bukan teks | `["array"]` | 422 "Pesan harus berupa teks." | Lulus |
| TC-12 | Validasi (BVA) | Tepat di batas | 1 karakter; 500 karakter; 500 emoji | 200 | Lulus |
| TC-13 | Status 503 | Chatbot dinonaktifkan admin | `chatbot_enabled=0` | 503 "Chatbot sedang tidak aktif." | Lulus |
| TC-14 | Keamanan keluaran | Jawaban/sumber berisi HTML | Jawaban `<img onerror>`, judul `<b>`, URL `javascript:` | Konten & judul di-escape, URL berbahaya menjadi `null` | Lulus |
| TC-15 | Rating (PB010) | Beri rating helpful/not helpful | — | Rating tersimpan di `chat_messages.rating` & `rated_at` | **Tertunda** – endpoint belum ada |

Sudah dicakup test lain (tidak diulang): CSRF 419 dan limit 429 (`ChatbotProtectionTest`), retrieval top-k/ambang skor (`KnowledgeRetrievalTest`), alur impor artikel → jawaban (`KnowledgeRagFlowTest`), sumber fallback FAQ/artikel (`ChatbotFallbackTest`).

---

## B. Pengujian widget (manual di browser)

Prasyarat: `php artisan serve` + `npm run dev`, minimal satu artikel terindeks dan satu entri quick reply aktif. Isi kolom **Hasil aktual** saat menguji.

| ID | Skenario | Langkah | Hasil yang diharapkan | Hasil aktual | Status |
|---|---|---|---|---|---|
| UI-01 | Buka widget pertama kali | Klik tombol chatbot | Sapaan + chip quick reply tampil | | Belum diuji |
| UI-02 | Klik quick reply | Klik salah satu chip | Chip terkirim sebagai pesan user, chip lama nonaktif, jawaban muncul | | Belum diuji |
| UI-03 | Tanya-jawab RAG | Ketik "Apa itu phishing?" → Kirim | Indikator mengetik, jawaban + kartu sumber; kartu bisa diklik ke artikel | | Belum diuji |
| UI-04 | Tombol kirim saat memproses | Kirim pesan, segera klik Kirim lagi | Tombol kirim nonaktif sampai jawaban datang; tidak ada pesan ganda | | Belum diuji |
| UI-05 | Pertanyaan lanjutan | Setelah UI-03, tanya "Bagaimana cara mencegahnya?" | Jawaban nyambung dengan konteks phishing | | Belum diuji |
| UI-06 | Riwayat saat pindah halaman | Bertanya, lalu buka halaman lain & buka widget | Riwayat percakapan masih tampil | | Belum diuji |
| UI-07 | Reset saat tab ditutup | Tutup tab, buka situs di tab baru | Percakapan baru (sapaan), riwayat lama tidak tampil | | Belum diuji |
| UI-08 | Sesi berakhir (404) | Hapus baris sesi di DB, lalu kirim pesan | Notice "Sesi percakapan telah berakhir. Percakapan dimulai kembali." + sapaan baru | | Belum diuji |
| UI-09 | Di luar topik | Tanya "Resep nasi goreng?" | Pesan khusus topik keamanan siber, tanpa sumber, tanpa tombol rating | | Belum diuji |
| UI-10 | Fallback AI | Isi `GEMINI_API_KEY` salah, tanya "Apa itu phishing?" | Pesan cadangan + tautan artikel/FAQ | | Belum diuji |
| UI-11 | Validasi 422 | Kirim 501 karakter (bypass maxlength via DevTools) | Notice kuning "Pesan maksimal 500 karakter." | | Belum diuji |
| UI-12 | Rate limit 429 | Kirim > 30 pesan dalam 1 menit | Notice "Terlalu banyak permintaan", input terkunci hitung mundur, lalu terbuka lagi | | Belum diuji |
| UI-13 | Chatbot nonaktif 503 | Admin nonaktifkan chatbot, kirim pesan | Notice merah, input terkunci "Chatbot sedang tidak aktif" | | Belum diuji |
| UI-14 | Jaringan putus | DevTools → Offline, kirim pesan | Notice "Tidak dapat terhubung ke server…" | | Belum diuji |
| UI-15 | XSS | Kirim `<img src=x onerror=alert(1)>` | Tidak ada alert; teks tampil aman | | Belum diuji |
| UI-16 | Rating | Klik 👍 / 👎 pada jawaban | Tombol aktif berganti; rating tersimpan | Hanya tampilan, tidak tersimpan | **Tertunda** |

---

## C. Temuan

| No | Temuan | Dampak | Rekomendasi |
|---|---|---|---|
| 1 | Rating jawaban (PB010) belum punya endpoint. Kolom `rating`/`rated_at` sudah ada, tetapi tombol 👍/👎 di widget hanya mengubah tampilan (`resources/js/chatbot.js`, fungsi `addBotMessage`). | Feedback pengguna tidak tercatat; analitik rating kosong. | Buat endpoint, misalnya `POST /api/chatbot/messages/{id}/rating` (validasi milik sesi, hanya pesan assistant, nilai `helpful`/`not_helpful`), lalu lengkapi TC-15. |
| 2 | `composer.json` mensyaratkan PHP ^8.3 (laravel/ai). Dengan PHP 8.2 seluruh test chatbot gagal dimuat (`Trait "Laravel\Ai\Promptable" not found`). | Anggota tim dengan PHP 8.2 tidak bisa menjalankan test. | Pastikan semua anggota tim memakai PHP ≥ 8.3 (mis. Laragon 8.3). |

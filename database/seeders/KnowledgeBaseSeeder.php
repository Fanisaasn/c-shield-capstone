<?php

namespace Database\Seeders;

use App\Models\KnowledgeEntry;
use App\Support\KnowledgeIngestionService;
use Illuminate\Database\Seeder;

/**
 * PB009: isi awal knowledge base chatbot.
 *
 * 1. Konten: artikel, materi belajar, dan flyer yang sudah dipublikasikan
 *    diimpor lewat KnowledgeIngestionService (sama dengan "knowledge:import").
 * 2. FAQ: pertanyaan umum keamanan siber (type = faq). FAQ yang ditandai
 *    is_quick_reply tampil sebagai tombol siap-klik di widget chatbot.
 *
 * Aman dijalankan berulang: FAQ dicari berdasarkan judulnya, dan entri hanya
 * diindeks ulang bila judul atau isinya berubah. Pengindeksan (embedding)
 * berjalan di antrean, jadi jalankan "php artisan queue:work" setelah seeding.
 */
class KnowledgeBaseSeeder extends Seeder
{
    /**
     * FAQ awal, urut sesuai sort_order. Judul dipakai sebagai label tombol
     * quick reply, jadi buat singkat dan berbentuk pertanyaan.
     *
     * @var list<array{title: string, content: string, is_quick_reply: bool}>
     */
    public const FAQS = [
        [
            'title' => 'Apa itu phishing?',
            'content' => 'Phishing adalah penipuan yang menyamar sebagai pihak tepercaya, seperti bank, e-commerce, kurir, atau instansi pemerintah, untuk mencuri data pribadi seperti kata sandi, PIN, kode OTP, atau nomor kartu. Phishing biasanya dikirim lewat email, SMS, atau WhatsApp berisi tautan ke situs palsu yang mirip aslinya. Ciri umumnya: pesan mendesak atau menakut-nakuti, alamat pengirim atau tautan yang janggal, dan permintaan data rahasia. Jangan klik tautan yang mencurigakan; buka situs atau aplikasi resmi secara langsung.',
            'is_quick_reply' => true,
        ],
        [
            'title' => 'Cara membuat kata sandi kuat?',
            'content' => 'Kata sandi yang kuat panjangnya minimal 12 karakter dan sulit ditebak. Gunakan gabungan beberapa kata acak (passphrase) atau campuran huruf besar, huruf kecil, angka, dan simbol. Hindari tanggal lahir, nama, nomor telepon, atau kata umum seperti "password123". Pakai kata sandi yang berbeda untuk setiap akun, dan simpan dengan aman menggunakan password manager. Aktifkan juga verifikasi dua langkah (2FA) agar akun tetap terlindungi meskipun kata sandi bocor.',
            'is_quick_reply' => true,
        ],
        [
            'title' => 'Akun saya diretas, harus apa?',
            'content' => 'Segera ganti kata sandi akun tersebut dan akun lain yang memakai kata sandi sama. Gunakan fitur pemulihan akun resmi bila Anda tidak bisa masuk. Keluarkan (log out) semua perangkat yang tidak dikenal, aktifkan verifikasi dua langkah (2FA), lalu periksa email dan nomor telepon pemulihan agar tidak diganti pelaku. Beri tahu teman dan keluarga bahwa akun Anda diretas supaya mereka tidak tertipu pesan dari pelaku. Bila ada kerugian finansial, segera hubungi bank melalui nomor resmi dan laporkan ke pihak berwenang.',
            'is_quick_reply' => true,
        ],
        [
            'title' => 'Apa itu verifikasi dua langkah (2FA)?',
            'content' => 'Verifikasi dua langkah (two-factor authentication/2FA) adalah lapisan keamanan tambahan setelah kata sandi. Saat masuk, Anda harus memasukkan kode kedua, misalnya dari SMS, aplikasi autentikator, atau kunci keamanan. Dengan 2FA, pelaku tetap tidak bisa masuk meskipun kata sandi Anda bocor. Aktifkan 2FA di akun penting seperti email, media sosial, WhatsApp, dan aplikasi perbankan, dan jangan pernah memberikan kodenya kepada siapa pun.',
            'is_quick_reply' => true,
        ],
        [
            'title' => 'Bagaimana mengenali penipuan online?',
            'content' => 'Waspadai tanda-tanda penipuan online berikut: tawaran yang terlalu menguntungkan (hadiah, undian, komisi besar tanpa usaha), desakan untuk segera bertindak, permintaan transfer uang atau kode OTP, tautan atau file dari nomor tidak dikenal, serta akun atau situs yang meniru pihak resmi. Selalu cek kebenarannya melalui kanal resmi, jangan mudah percaya pada pesan berantai, dan jangan pernah membagikan data pribadi atau kode rahasia.',
            'is_quick_reply' => true,
        ],
        [
            'title' => 'Ke mana melaporkan penipuan online?',
            'content' => 'Simpan bukti seperti tangkapan layar percakapan, nomor atau akun pelaku, dan bukti transfer. Bila ada transaksi, segera hubungi bank atau penyedia dompet digital melalui nomor resmi untuk meminta pemblokiran. Laporkan tindak pidana siber ke Polri melalui patrolisiber.id, dan laporkan konten negatif atau situs penipuan ke Kementerian Komunikasi dan Digital melalui aduankonten.id. Anda juga bisa mengecek atau melaporkan rekening penipu di cekrekening.id.',
            'is_quick_reply' => true,
        ],
        [
            'title' => 'Apa yang harus dilakukan jika terlanjur mengklik tautan phishing?',
            'content' => 'Jangan panik dan jangan memasukkan data apa pun di halaman tersebut. Bila Anda sudah terlanjur mengisi kata sandi, segera ganti kata sandi akun itu dan aktifkan verifikasi dua langkah. Bila Anda memasukkan data kartu atau rekening, segera hubungi bank melalui nomor resmi untuk memblokirnya. Bila ada file yang terunduh, jangan dibuka, hapus file tersebut, lalu pindai perangkat dengan antivirus. Pantau aktivitas akun dan rekening Anda selama beberapa hari ke depan.',
            'is_quick_reply' => false,
        ],
        [
            'title' => 'Bolehkah memberikan kode OTP kepada orang lain?',
            'content' => 'Tidak. Kode OTP (one-time password) bersifat rahasia dan hanya untuk Anda. Bank, operator seluler, kurir, e-commerce, maupun instansi resmi tidak akan pernah meminta kode OTP Anda. Siapa pun yang meminta OTP, termasuk yang mengaku petugas atau kerabat, patut dicurigai sebagai penipu, karena kode itu bisa dipakai untuk mengambil alih akun atau menguras rekening Anda.',
            'is_quick_reply' => false,
        ],
        [
            'title' => 'Bagaimana jika menerima file APK dari WhatsApp?',
            'content' => 'Jangan diunduh atau dipasang. File APK yang dikirim lewat WhatsApp, misalnya berkedok undangan pernikahan, tagihan, resi paket, atau surat tilang, sering berisi malware yang bisa membaca SMS dan kode OTP lalu menguras rekening. Pasang aplikasi hanya dari toko aplikasi resmi seperti Google Play Store. Bila Anda terlanjur memasangnya, segera putuskan internet, hapus aplikasi tersebut, hubungi bank melalui nomor resmi, dan ganti kata sandi akun penting dari perangkat lain.',
            'is_quick_reply' => false,
        ],
        [
            'title' => 'Apa itu malware?',
            'content' => 'Malware (malicious software) adalah perangkat lunak berbahaya yang dibuat untuk merusak perangkat, mencuri data, atau mengambil alih sistem. Jenisnya antara lain virus, trojan, spyware, ransomware, dan stealer pencuri kata sandi. Malware biasanya menyebar lewat file atau aplikasi dari sumber tidak resmi, lampiran email, tautan mencurigakan, dan software bajakan. Lindungi diri dengan memasang aplikasi dari sumber resmi, rutin memperbarui sistem, dan memakai antivirus.',
            'is_quick_reply' => false,
        ],
        [
            'title' => 'Apa itu ransomware?',
            'content' => 'Ransomware adalah malware yang mengunci atau mengenkripsi file di perangkat, lalu pelaku meminta tebusan agar file bisa dibuka kembali. Membayar tebusan tidak menjamin file kembali dan justru mendorong kejahatan berulang. Pencegahan terbaik adalah rutin membuat cadangan (backup) data di tempat terpisah, memperbarui sistem dan aplikasi, serta tidak membuka lampiran atau tautan yang mencurigakan.',
            'is_quick_reply' => false,
        ],
        [
            'title' => 'Apakah aman memakai Wi-Fi publik?',
            'content' => 'Wi-Fi publik di kafe, bandara, atau tempat umum lain berisiko karena lalu lintas data bisa disadap, dan pelaku bisa membuat jaringan palsu dengan nama yang mirip. Hindari transaksi perbankan atau memasukkan kata sandi saat memakai Wi-Fi publik. Pastikan situs memakai HTTPS, matikan fitur sambung otomatis ke Wi-Fi, dan gunakan data seluler atau VPN tepercaya untuk aktivitas penting.',
            'is_quick_reply' => false,
        ],
        [
            'title' => 'Bagaimana cara aman memindai QR code?',
            'content' => 'Pelaku bisa menempelkan QR code palsu di atas QR code asli, misalnya di tempat parkir atau meja kasir, atau mengirimkannya lewat pesan. Sebelum membayar, periksa nama penerima dan nominal yang muncul di aplikasi. Setelah memindai, perhatikan alamat situs yang dibuka, dan jangan memasukkan data login atau data pribadi bila alamatnya mencurigakan. Jangan memindai QR code dari sumber yang tidak jelas.',
            'is_quick_reply' => false,
        ],
        [
            'title' => 'Bagaimana cara mengecek apakah data saya bocor?',
            'content' => 'Anda bisa mengecek apakah alamat email Anda pernah muncul dalam kebocoran data melalui situs haveibeenpwned.com. Bila email Anda tercantum, segera ganti kata sandi akun terkait dan akun lain yang memakai kata sandi sama, lalu aktifkan verifikasi dua langkah. Waspadai juga pesan penipuan yang memakai data pribadi Anda agar terlihat meyakinkan.',
            'is_quick_reply' => false,
        ],
    ];

    public function run(KnowledgeIngestionService $service): void
    {
        foreach (KnowledgeIngestionService::SOURCE_TYPES as $type) {
            $result = $service->importAll($type);
            $this->command?->info("Knowledge base ({$type}): ".json_encode($result));
        }

        $this->seedFaqs($service);

        $this->command?->info('Entri baru/berubah masuk antrean pengindeksan; jalankan "php artisan queue:work".');
    }

    private function seedFaqs(KnowledgeIngestionService $service): void
    {
        foreach (self::FAQS as $index => $faq) {
            $entry = KnowledgeEntry::query()
                ->where('type', 'faq')
                ->where('title', $faq['title'])
                ->first();

            // save() hanya mengantrekan indeks ulang bila judul/isi berubah.
            $service->save([
                ...$faq,
                'type' => 'faq',
                'source_type' => 'manual',
                'is_active' => true,
                'sort_order' => $index + 1,
            ], $entry);
        }
    }
}

<?php

// PB011: sinkronisasi data kerentanan dari CISA KEV dan NVD.
// Semua alamat, batas, dan jadwal yang mungkin berubah ada di sini.
return [

    // Sumber yang ikut disinkronkan oleh scheduler dan sync manual.
    'sources' => ['cisa_kev', 'nvd'],

    // Jadwal sinkronisasi harian (zona waktu aplikasi, Asia/Jakarta).
    // Butuh "php artisan schedule:work" (lokal) atau cron "schedule:run" (server).
    'schedule_at' => env('VULNERABILITY_SYNC_AT', '02:00'),

    // Log "running" yang tidak bergerak selama ini dianggap macet (worker mati),
    // sehingga sync baru tetap boleh dijalankan.
    'stale_after_minutes' => (int) env('VULNERABILITY_SYNC_STALE_MINUTES', 30),

    // Jumlah data yang disimpan per batch ke database.
    'batch_size' => 500,

    // Templat tautan detail CVE untuk kolom source_url.
    'detail_url' => 'https://nvd.nist.gov/vuln/detail/{cve}',

    /*
    | CISA Known Exploited Vulnerabilities: satu berkas JSON berisi seluruh
    | katalog (kerentanan yang terbukti dieksploitasi), tanpa API key.
    */
    'cisa_kev' => [
        'url' => env('CISA_KEV_URL', 'https://www.cisa.gov/sites/default/files/feeds/known_exploited_vulnerabilities.json'),
        'timeout' => (int) env('CISA_KEV_TIMEOUT', 60),
    ],

    /*
    | NVD CVE API 2.0: hanya CVE yang berubah sejak sync sukses terakhir yang
    | diambil (lastModStartDate/lastModEndDate, maks. 120 hari per permintaan).
    | Tanpa API key batasnya 5 permintaan / 30 detik, jadi jeda antarhalaman
    | dibuat lebih panjang. Minta key gratis: https://nvd.nist.gov/developers/request-an-api-key
    */
    'nvd' => [
        'url' => env('NVD_API_URL', 'https://services.nvd.nist.gov/rest/json/cves/2.0'),
        'api_key' => env('NVD_API_KEY'),
        'timeout' => (int) env('NVD_TIMEOUT', 60),
        'page_size' => (int) env('NVD_PAGE_SIZE', 2000),
        // Rentang awal bila belum pernah ada sync NVD yang sukses.
        'initial_days' => (int) env('NVD_INITIAL_DAYS', 7),
        // Batas rentang lastMod dari NVD.
        'max_range_days' => 120,
        // Jeda antarhalaman (ms): tanpa key / dengan key.
        'delay_ms' => (int) env('NVD_DELAY_MS', 6500),
        'delay_ms_with_key' => (int) env('NVD_DELAY_MS_WITH_KEY', 700),
    ],

];

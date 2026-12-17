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

    /*
    |--------------------------------------------------------------------------
    | Pencarian kerentanan untuk chatbot (PB011)
    |--------------------------------------------------------------------------
    */
    'search' => [
        // Jumlah kerentanan & peringatan BSSN yang dikembalikan.
        'limit' => (int) env('VULNERABILITY_SEARCH_LIMIT', 5),
        'warning_limit' => 3,
        // Kandidat yang diperiksa sebelum disaring per kata utuh.
        'candidate_limit' => 300,
    ],

    // Nama produk di database yang terlalu umum untuk dideteksi dari pertanyaan
    // (dipakai saat produk tidak ada di katalog di bawah).
    'generic_products' => [
        'core', 'kernel', 'framework', 'server', 'router', 'firmware', 'plugin', 'portal',
        'gateway', 'camera', 'multiple products', 'application', 'mail', 'client', 'agent',
        'manager', 'browser', 'driver', 'library', 'service', 'system', 'network', 'cloud',
        'mobile', 'web', 'admin', 'api', 'app', 'login', 'security', 'update', 'office',
        'edge', 'word', 'player', 'media', 'console', 'phone', 'android', 'windows',
        'backup', 'firewall', 'antivirus', 'desktop', 'director', 'docs', 'enterprise', 'forms',
        'frontend', 'helpdesk', 'platform', 'project', 'publisher', 'reader', 'routers',
        'runtime', 'tools', 'viewer', 'webmail', 'workspace', 'sense', 'dawn', 'compact',
        'auditor', 'defender', 'expedition', 'pixel', 'microsoft', 'password', 'email',
        'database', 'storage', 'monitor', 'dashboard', 'printer', 'scanner', 'wifi', 'vpn',
    ],

    // Nama produk dari database (di luar katalog) hanya dideteksi bila
    // pertanyaan memang menanyakan kerentanan, agar kata umum seperti
    // "backup" tidak dianggap produk.
    'vulnerability_keywords' => [
        'kerentanan', 'rentan', 'celah', 'cve', 'vulnerab', 'patch', 'eksploit', 'exploit',
        'bug', 'peringatan', 'pembaruan keamanan', 'update keamanan', 'diretas', 'zero-day', 'zero day',
    ],

    // Pertanyaan berisi kata "aman" dianggap menanyakan kerentanan produk,
    // kecuali pertanyaan cara/tips seperti "bagaimana cara aman memakai WhatsApp".
    'how_to_words' => ['cara', 'bagaimana', 'gimana', 'tips', 'langkah', 'agar', 'supaya'],

    /*
    | Katalog produk: nama tampilan => alias yang mungkin diketik pengguna dan
    | aturan pencocokan ke kolom vendor/product. Setiap aturan berisi vendor
    | dan/atau product (dicocokkan per kata utuh, tidak peka huruf besar);
    | baris cocok bila memenuhi salah satu aturan. Alias yang lebih panjang
    | didahulukan, jadi "google chrome" menang atas "chrome".
    */
    'products' => [
        'WordPress' => ['aliases' => ['wordpress', 'wp'], 'match' => [['vendor' => 'wordpress'], ['product' => 'wordpress']]],
        'Joomla' => ['aliases' => ['joomla'], 'match' => [['product' => 'joomla']]],
        'Drupal' => ['aliases' => ['drupal'], 'match' => [['vendor' => 'drupal'], ['product' => 'drupal']]],
        'Moodle' => ['aliases' => ['moodle'], 'match' => [['product' => 'moodle']]],
        'Laravel' => ['aliases' => ['laravel'], 'match' => [['vendor' => 'laravel']]],
        // Vendor, bukan produk: "MongoDB / Php Driver" bukan kerentanan PHP.
        'PHP' => ['aliases' => ['php'], 'match' => [['vendor' => 'php'], ['vendor' => 'php group']]],
        'cPanel' => ['aliases' => ['cpanel', 'whm'], 'match' => [['product' => 'cpanel']]],
        'Apache' => ['aliases' => ['apache'], 'match' => [['vendor' => 'apache']]],
        'Apache Tomcat' => ['aliases' => ['tomcat'], 'match' => [['product' => 'tomcat']]],
        'Apache Struts' => ['aliases' => ['struts'], 'match' => [['product' => 'struts']]],
        'Nginx' => ['aliases' => ['nginx'], 'match' => [['product' => 'nginx']]],
        'MySQL' => ['aliases' => ['mysql'], 'match' => [['product' => 'mysql']]],
        'MariaDB' => ['aliases' => ['mariadb'], 'match' => [['product' => 'mariadb']]],
        'PostgreSQL' => ['aliases' => ['postgresql', 'postgres'], 'match' => [['product' => 'postgresql']]],
        'OpenSSL' => ['aliases' => ['openssl'], 'match' => [['product' => 'openssl']]],
        'OpenSSH' => ['aliases' => ['openssh', 'ssh'], 'match' => [['product' => 'openssh']]],
        'Linux' => ['aliases' => ['linux'], 'match' => [['vendor' => 'linux']]],
        'Java' => ['aliases' => ['java', 'jre', 'jdk'], 'match' => [['vendor' => 'oracle', 'product' => 'java'], ['product' => 'jdk'], ['product' => 'jre']]],
        'Microsoft Windows' => ['aliases' => ['windows'], 'match' => [['vendor' => 'microsoft', 'product' => 'windows']]],
        'Microsoft Office' => ['aliases' => ['microsoft office', 'ms office', 'office 365', 'microsoft 365', 'excel', 'powerpoint', 'outlook'], 'match' => [['vendor' => 'microsoft', 'product' => 'office'], ['vendor' => 'microsoft', 'product' => 'excel'], ['vendor' => 'microsoft', 'product' => 'outlook'], ['vendor' => 'microsoft', 'product' => 'powerpoint']]],
        'Microsoft Exchange' => ['aliases' => ['exchange server', 'microsoft exchange', 'ms exchange'], 'match' => [['vendor' => 'microsoft', 'product' => 'exchange server']]],
        'Microsoft Edge' => ['aliases' => ['microsoft edge'], 'match' => [['vendor' => 'microsoft', 'product' => 'edge']]],
        'Google Chrome' => ['aliases' => ['google chrome', 'chrome'], 'match' => [['vendor' => 'google', 'product' => 'chrome']]],
        'Mozilla Firefox' => ['aliases' => ['firefox'], 'match' => [['product' => 'firefox']]],
        'Android' => ['aliases' => ['android'], 'match' => [['vendor' => 'android'], ['product' => 'android']]],
        'Apple iOS' => ['aliases' => ['iphone', 'ipad', 'ios', 'ipados'], 'match' => [['vendor' => 'apple', 'product' => 'ios'], ['vendor' => 'apple', 'product' => 'ipados']]],
        'Apple macOS' => ['aliases' => ['macos', 'macbook', 'mac os'], 'match' => [['vendor' => 'apple', 'product' => 'macos']]],
        'WhatsApp' => ['aliases' => ['whatsapp', 'wa'], 'match' => [['product' => 'whatsapp']]],
        'Telegram' => ['aliases' => ['telegram'], 'match' => [['product' => 'telegram']]],
        'Zoom' => ['aliases' => ['zoom'], 'match' => [['vendor' => 'zoom']]],
        'Adobe Acrobat Reader' => ['aliases' => ['adobe reader', 'acrobat', 'adobe acrobat'], 'match' => [['vendor' => 'adobe', 'product' => 'acrobat'], ['vendor' => 'adobe', 'product' => 'reader']]],
        'Zimbra' => ['aliases' => ['zimbra'], 'match' => [['product' => 'zimbra']]],
        'MikroTik RouterOS' => ['aliases' => ['mikrotik', 'routeros', 'winbox'], 'match' => [['vendor' => 'mikrotik']]],
        'Fortinet' => ['aliases' => ['fortinet', 'fortigate', 'fortios', 'forticlient', 'fortiweb'], 'match' => [['vendor' => 'fortinet']]],
        'Cisco' => ['aliases' => ['cisco'], 'match' => [['vendor' => 'cisco']]],
        'Citrix NetScaler' => ['aliases' => ['citrix', 'netscaler'], 'match' => [['vendor' => 'citrix']]],
        'Ivanti' => ['aliases' => ['ivanti', 'pulse secure'], 'match' => [['vendor' => 'ivanti'], ['vendor' => 'pulse secure']]],
        'VMware' => ['aliases' => ['vmware', 'esxi', 'vcenter'], 'match' => [['vendor' => 'vmware'], ['product' => 'vmware'], ['product' => 'esxi'], ['product' => 'vcenter']]],
        'Oracle WebLogic' => ['aliases' => ['weblogic'], 'match' => [['product' => 'weblogic']]],
        'SAP' => ['aliases' => ['sap', 'netweaver'], 'match' => [['vendor' => 'sap']]],
        'Atlassian Confluence' => ['aliases' => ['confluence'], 'match' => [['product' => 'confluence']]],
        'Atlassian Jira' => ['aliases' => ['jira'], 'match' => [['product' => 'jira']]],
        'GitLab' => ['aliases' => ['gitlab'], 'match' => [['vendor' => 'gitlab'], ['product' => 'gitlab']]],
        'TP-Link' => ['aliases' => ['tp-link', 'tplink'], 'match' => [['vendor' => 'tp-link']]],
        'D-Link' => ['aliases' => ['d-link', 'dlink'], 'match' => [['vendor' => 'd-link']]],
        'Hikvision' => ['aliases' => ['hikvision'], 'match' => [['vendor' => 'hikvision']]],
    ],

];

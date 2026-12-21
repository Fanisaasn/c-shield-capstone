<?php

namespace App\Services\Vulnerabilities;

use App\Models\Vulnerability;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Deteksi produk/teknologi dan nomor CVE dari pertanyaan User (PB011).
 *
 * Urutan:
 * 1. Katalog di config/vulnerabilities.php (alias → aturan vendor/produk).
 * 2. Nama produk yang ada di tabel vulnerabilities (mis. "NetWeaver"),
 *    selain nama yang terlalu umum, dan hanya bila pertanyaan memang
 *    menanyakan kerentanan.
 *
 * Semua pencocokan memakai kata utuh, sehingga "php" tidak cocok dengan
 * "phpmailer" dan "ios" tidak cocok dengan "fortios".
 */
class ProductDetector
{
    public const CACHE_KEY = 'vulnerabilities:known-products';

    /**
     * Produk yang disebut dalam pertanyaan.
     *
     * @return array{name: string, match: list<array{vendor?: string, product?: string}>}|null
     */
    public function detect(string $question): ?array
    {
        $text = $this->normalize($question);

        if ($text === '') {
            return null;
        }

        return $this->fromCatalog($text)
            ?? ($this->asksAboutVulnerability($text) ? $this->fromDatabase($text) : null);
    }

    /**
     * Pertanyaan menanyakan kerentanan: memuat kata kunci kerentanan, atau
     * menanyakan apakah sesuatu "aman" (kata utuh, bukan "keamanan"/
     * "mengamankan") dan bukan pertanyaan cara/tips.
     */
    public function asksAboutVulnerability(string $question): bool
    {
        $text = Str::lower($question);

        if (Str::contains($text, (array) config('vulnerabilities.vulnerability_keywords', []))) {
            return true;
        }

        if (! self::containsTerm($text, 'aman')) {
            return false;
        }

        foreach ((array) config('vulnerabilities.how_to_words', []) as $word) {
            if (self::containsTerm($text, (string) $word)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Nomor CVE pertama dalam pertanyaan, mis. "cve-2024-3400" → "CVE-2024-3400".
     */
    public function detectCve(string $question): ?string
    {
        return preg_match('/\bCVE-\d{4}-\d{4,}\b/i', $question, $match) ? strtoupper($match[0]) : null;
    }

    /**
     * Apakah $term muncul sebagai kata/frasa utuh di $text (keduanya huruf kecil).
     */
    public static function containsTerm(string $text, string $term): bool
    {
        $term = Str::lower(trim($term));

        if ($term === '') {
            return false;
        }

        return preg_match('/(?<![\p{L}\p{N}])'.preg_quote($term, '/').'(?![\p{L}\p{N}])/u', Str::lower($text)) === 1;
    }

    /** Hapus cache nama produk; dipanggil setelah sync menambah data. */
    public static function forgetKnownProducts(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    private function fromCatalog(string $text): ?array
    {
        $candidates = [];

        foreach ((array) config('vulnerabilities.products', []) as $name => $product) {
            foreach ((array) ($product['aliases'] ?? []) as $alias) {
                if (self::containsTerm($text, (string) $alias)) {
                    $candidates[] = ['name' => (string) $name, 'match' => $this->rules($product['match'] ?? []), 'length' => mb_strlen((string) $alias)];
                }
            }
        }

        if ($candidates === []) {
            return null;
        }

        // Alias terpanjang paling spesifik ("microsoft edge" > "edge").
        usort($candidates, fn ($a, $b) => $b['length'] <=> $a['length']);

        return ['name' => $candidates[0]['name'], 'match' => $candidates[0]['match']];
    }

    private function fromDatabase(string $text): ?array
    {
        $best = null;

        foreach ($this->knownProducts() as $product) {
            if (self::containsTerm($text, $product) && ($best === null || mb_strlen($product) > mb_strlen($best))) {
                $best = $product;
            }
        }

        if ($best === null) {
            return null;
        }

        $display = Vulnerability::query()
            ->whereRaw('LOWER(product) = ?', [$best])
            ->value('product');

        return ['name' => (string) ($display ?? Str::title($best)), 'match' => [['product' => $best]]];
    }

    /**
     * Nama produk (huruf kecil) dari tabel vulnerabilities yang layak dideteksi.
     *
     * @return list<string>
     */
    private function knownProducts(): array
    {
        return Cache::remember(self::CACHE_KEY, now()->addHours(6), function () {
            $generic = array_map('strtolower', (array) config('vulnerabilities.generic_products', []));

            return Vulnerability::query()
                ->distinct()
                ->pluck('product')
                ->map(fn ($product) => Str::lower(trim((string) $product)))
                ->filter(fn (string $product) => mb_strlen($product) >= 4
                    && preg_match('/\p{L}/u', $product)
                    && ! in_array($product, $generic, true))
                ->unique()
                ->values()
                ->all();
        });
    }

    /** @return list<array{vendor?: string, product?: string}> */
    private function rules(mixed $rules): array
    {
        return array_values(array_filter(array_map(
            fn ($rule) => array_filter([
                'vendor' => isset($rule['vendor']) ? Str::lower((string) $rule['vendor']) : null,
                'product' => isset($rule['product']) ? Str::lower((string) $rule['product']) : null,
            ]),
            (array) $rules,
        )));
    }

    private function normalize(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', Str::lower($text)));
    }
}

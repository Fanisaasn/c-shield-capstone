<?php

namespace App\Services\Vulnerabilities;

use App\Exceptions\VulnerabilitySyncException;
use App\Models\Vulnerability;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Mengambil katalog CISA Known Exploited Vulnerabilities (PB011).
 *
 * Feed berisi seluruh katalog dalam satu berkas JSON, sehingga setiap sync
 * membaca ulang semuanya; VulnerabilitySyncService yang memilah data baru,
 * berubah, atau tetap.
 */
class CisaKevClient
{
    /**
     * @return list<array<string, mixed>> baris siap simpan ke tabel vulnerabilities
     */
    public function fetch(): array
    {
        $config = config('vulnerabilities.cisa_kev');

        try {
            $response = Http::timeout($config['timeout'])
                ->acceptJson()
                ->retry(3, 2000, fn ($e) => $e instanceof ConnectionException, throw: false)
                ->get($config['url']);
        } catch (ConnectionException) {
            throw new VulnerabilitySyncException('CISA KEV tidak dapat dihubungi atau melebihi batas waktu.');
        }

        if ($response->failed()) {
            throw new VulnerabilitySyncException("CISA KEV gagal diakses (HTTP {$response->status()}).");
        }

        $items = $response->json('vulnerabilities');

        if (! is_array($items)) {
            throw new VulnerabilitySyncException('Format feed CISA KEV tidak dikenali (field "vulnerabilities" tidak ada).');
        }

        $records = [];

        foreach ($items as $item) {
            $record = is_array($item) ? $this->normalize($item) : null;

            if ($record !== null) {
                $records[] = $record;
            }
        }

        return $records;
    }

    /**
     * Petakan satu item feed ke kolom tabel. Item tanpa CVE/produk dilewati.
     */
    private function normalize(array $item): ?array
    {
        $cve = strtoupper(trim((string) ($item['cveID'] ?? '')));
        $product = trim((string) ($item['product'] ?? ''));

        if (! preg_match('/^CVE-\d{4}-\d{4,}$/', $cve) || $product === '') {
            return null;
        }

        $vendor = trim((string) ($item['vendorProject'] ?? ''));
        $name = trim((string) ($item['vulnerabilityName'] ?? ''));

        return [
            'cve_id' => $cve,
            'title' => Str::limit($name !== '' ? $name : "{$cve} pada {$product}", 250),
            'vendor' => $vendor !== '' ? Str::limit($vendor, 150, '') : null,
            'product' => Str::limit($product, 150, ''),
            'description' => $this->nullableText($item['shortDescription'] ?? null),
            // KEV tidak menyertakan skor CVSS.
            'severity' => 'Unknown',
            'cvss_score' => null,
            'published_date' => $this->date($item['dateAdded'] ?? null),
            'recommendation' => $this->nullableText($item['requiredAction'] ?? null),
            'source' => Vulnerability::SOURCE_CISA_KEV,
            'source_url' => str_replace('{cve}', $cve, (string) config('vulnerabilities.detail_url')),
        ];
    }

    private function nullableText(mixed $value): ?string
    {
        $text = trim((string) $value);

        return $text !== '' ? $text : null;
    }

    private function date(mixed $value): ?string
    {
        $value = trim((string) $value);

        return preg_match('/^\d{4}-\d{2}-\d{2}/', $value) ? substr($value, 0, 10) : null;
    }
}

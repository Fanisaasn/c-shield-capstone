<?php

namespace App\Services\Vulnerabilities;

use App\Exceptions\VulnerabilitySyncException;
use App\Models\Vulnerability;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Mengambil CVE dari NVD CVE API 2.0 per halaman (PB011).
 *
 * Hanya CVE yang berubah pada rentang lastModStartDate–lastModEndDate yang
 * diambil, sehingga sync harian cukup memproses perubahan terbaru.
 */
class NvdClient
{
    /**
     * Ambil satu halaman hasil.
     *
     * "next" berisi startIndex halaman berikutnya, atau null bila sudah habis.
     *
     * @return array{records: list<array<string, mixed>>, skipped: int, total: int, next: ?int}
     */
    public function fetchPage(CarbonInterface $from, CarbonInterface $to, int $startIndex = 0): array
    {
        $config = config('vulnerabilities.nvd');
        $pageSize = max(1, min(2000, (int) $config['page_size']));

        $request = Http::timeout($config['timeout'])
            ->acceptJson()
            ->retry(3, 6000, fn ($e) => $e instanceof ConnectionException
                || ($e instanceof RequestException && in_array($e->response->status(), [403, 429, 500, 502, 503, 504], true)), throw: false);

        if (filled($config['api_key'])) {
            $request = $request->withHeaders(['apiKey' => $config['api_key']]);
        }

        try {
            $response = $request->get($config['url'], [
                'lastModStartDate' => $this->format($from),
                'lastModEndDate' => $this->format($to),
                'startIndex' => $startIndex,
                'resultsPerPage' => $pageSize,
            ]);
        } catch (ConnectionException) {
            throw new VulnerabilitySyncException('NVD API tidak dapat dihubungi atau melebihi batas waktu.');
        }

        if ($response->failed()) {
            $hint = in_array($response->status(), [403, 429], true)
                ? ' Batas permintaan NVD terlampaui; isi NVD_API_KEY atau coba lagi nanti.'
                : '';

            throw new VulnerabilitySyncException("NVD API gagal diakses (HTTP {$response->status()}).{$hint}");
        }

        $items = $response->json('vulnerabilities');
        $total = $response->json('totalResults');

        if (! is_array($items) || ! is_numeric($total)) {
            throw new VulnerabilitySyncException('Format respons NVD tidak dikenali.');
        }

        $records = [];
        $skipped = 0;

        foreach ($items as $item) {
            $record = is_array($item['cve'] ?? null) ? $this->normalize($item['cve']) : null;

            if ($record === null) {
                $skipped++;

                continue;
            }

            $records[] = $record;
        }

        $next = $startIndex + count($items);

        return [
            'records' => $records,
            'skipped' => $skipped,
            'total' => (int) $total,
            'next' => ($items !== [] && $next < (int) $total) ? $next : null,
        ];
    }

    /** Jeda antarhalaman agar tidak melewati batas permintaan NVD. */
    public function delayMilliseconds(): int
    {
        $config = config('vulnerabilities.nvd');

        return max(0, (int) (filled($config['api_key']) ? $config['delay_ms_with_key'] : $config['delay_ms']));
    }

    /**
     * Petakan satu objek "cve" NVD ke kolom tabel.
     * CVE yang ditolak (Rejected) atau belum punya data produk (CPE) dilewati;
     * CVE tersebut akan terambil lagi setelah NVD selesai menganalisisnya,
     * karena lastModified-nya ikut berubah.
     */
    private function normalize(array $cve): ?array
    {
        $id = strtoupper(trim((string) ($cve['id'] ?? '')));

        if (! preg_match('/^CVE-\d{4}-\d{4,}$/', $id) || ($cve['vulnStatus'] ?? null) === 'Rejected') {
            return null;
        }

        [$vendor, $product] = $this->vendorProduct($cve['configurations'] ?? []);

        if ($product === null) {
            return null;
        }

        $description = $this->description($cve['descriptions'] ?? []);
        [$severity, $score] = $this->severity($cve['metrics'] ?? []);

        return [
            'cve_id' => $id,
            'title' => $this->title($id, $vendor, $product),
            'vendor' => $vendor,
            'product' => $product,
            'description' => $description,
            'severity' => $severity,
            'cvss_score' => $score,
            'published_date' => $this->date($cve['published'] ?? null),
            // NVD tidak menyediakan langkah perbaikan terstruktur.
            'recommendation' => null,
            'source' => Vulnerability::SOURCE_NVD,
            'source_url' => str_replace('{cve}', $id, (string) config('vulnerabilities.detail_url')),
        ];
    }

    /**
     * Vendor & produk dari CPE rentan pertama, mis.
     * "cpe:2.3:a:wordpress:wordpress:*:..." → ["Wordpress", "Wordpress"].
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function vendorProduct(mixed $configurations): array
    {
        $fallback = null;

        foreach ((array) $configurations as $configuration) {
            foreach ((array) ($configuration['nodes'] ?? []) as $node) {
                foreach ((array) ($node['cpeMatch'] ?? []) as $match) {
                    $parts = explode(':', (string) ($match['criteria'] ?? ''));

                    if (count($parts) < 5 || $parts[4] === '' || $parts[4] === '*') {
                        continue;
                    }

                    $pair = [$parts[3] !== '*' ? $this->humanize($parts[3]) : null, $this->humanize($parts[4])];

                    if (($match['vulnerable'] ?? false) === true) {
                        return $pair;
                    }

                    $fallback ??= $pair;
                }
            }
        }

        return $fallback ?? [null, null];
    }

    private function humanize(string $value): string
    {
        $value = str_replace(['\\', '_'], ['', ' '], $value);

        return Str::limit(Str::title($value), 150, '');
    }

    private function description(mixed $descriptions): ?string
    {
        $fallback = null;

        foreach ((array) $descriptions as $description) {
            $text = trim((string) ($description['value'] ?? ''));

            if ($text === '') {
                continue;
            }

            if (($description['lang'] ?? null) === 'en') {
                return $text;
            }

            $fallback ??= $text;
        }

        return $fallback;
    }

    private function title(string $id, ?string $vendor, string $product): string
    {
        $subject = $vendor !== null && strcasecmp($vendor, $product) !== 0 ? "{$vendor} {$product}" : $product;

        return Str::limit("{$id}: kerentanan pada {$subject}", 250);
    }

    /**
     * Severity & skor CVSS dengan urutan prioritas v4.0 → v3.1 → v3.0 → v2.
     * Metrik "Primary" (dari NVD) didahulukan daripada skor pihak lain.
     *
     * @return array{0: string, 1: ?float}
     */
    private function severity(mixed $metrics): array
    {
        foreach (['cvssMetricV40', 'cvssMetricV31', 'cvssMetricV30', 'cvssMetricV2'] as $key) {
            $list = array_values(array_filter((array) ($metrics[$key] ?? []), 'is_array'));

            if ($list === []) {
                continue;
            }

            usort($list, fn ($a, $b) => (($b['type'] ?? '') === 'Primary') <=> (($a['type'] ?? '') === 'Primary'));
            $metric = $list[0];

            $score = $metric['cvssData']['baseScore'] ?? null;
            $severity = $metric['cvssData']['baseSeverity'] ?? $metric['baseSeverity'] ?? null;

            return [
                $this->mapSeverity($severity, is_numeric($score) ? (float) $score : null),
                is_numeric($score) ? round((float) $score, 1) : null,
            ];
        }

        return ['Unknown', null];
    }

    private function mapSeverity(mixed $severity, ?float $score): string
    {
        $label = Str::title(strtolower((string) $severity));

        if (in_array($label, ['Critical', 'High', 'Medium', 'Low'], true)) {
            return $label;
        }

        // Tanpa label: turunkan dari skor (rentang CVSS v3).
        return match (true) {
            $score === null => 'Unknown',
            $score >= 9.0 => 'Critical',
            $score >= 7.0 => 'High',
            $score >= 4.0 => 'Medium',
            $score > 0.0 => 'Low',
            default => 'Unknown',
        };
    }

    private function date(mixed $value): ?string
    {
        $value = trim((string) $value);

        return preg_match('/^\d{4}-\d{2}-\d{2}/', $value) ? substr($value, 0, 10) : null;
    }

    /** Format tanggal yang diterima NVD: ISO-8601 dengan milidetik dan offset. */
    private function format(CarbonInterface $date): string
    {
        return $date->copy()->utc()->format('Y-m-d\TH:i:s.vP');
    }
}

<?php

namespace App\Jobs;

use App\Exceptions\VulnerabilitySyncException;
use App\Models\Vulnerability;
use App\Models\VulnerabilitySyncLog;
use App\Services\Vulnerabilities\NvdClient;
use App\Services\Vulnerabilities\VulnerabilitySyncService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Sync manual dari admin (PB011): satu job per sumber.
 *
 * NVD diproses satu halaman per job; job berikutnya dijadwalkan dengan jeda
 * agar setiap job tetap di bawah retry_after antrean (90 detik) dan tidak
 * melampaui batas permintaan NVD.
 */
class SyncVulnerabilitiesJob implements ShouldQueue
{
    use Queueable;

    // Kegagalan dicatat di vulnerability_sync_logs; admin bisa sync ulang.
    public int $tries = 1;

    // Harus di bawah retry_after antrean database (90 detik).
    public int $timeout = 80;

    public bool $failOnTimeout = true;

    /**
     * @param  array<string, mixed>  $tally  ringkasan halaman NVD sebelumnya
     */
    public function __construct(
        public int $logId,
        public ?string $from = null,
        public ?string $to = null,
        public int $startIndex = 0,
        public array $tally = [],
    ) {}

    public function handle(VulnerabilitySyncService $sync, NvdClient $nvd): void
    {
        $log = VulnerabilitySyncLog::find($this->logId);

        // Log sudah ditutup (mis. dihentikan karena macet): jangan lanjut.
        if ($log === null || $log->status !== VulnerabilitySyncLog::STATUS_RUNNING) {
            return;
        }

        try {
            if ($log->source !== Vulnerability::SOURCE_NVD) {
                $sync->run($log);

                return;
            }

            if ($this->from === null || $this->to === null) {
                [$from, $to, $tally] = $sync->nvdWindow($log);
            } else {
                [$from, $to, $tally] = [CarbonImmutable::parse($this->from), CarbonImmutable::parse($this->to), $this->tally];
            }

            $page = $sync->syncNvdPage($log, $from, $to, $this->startIndex, $tally);

            if ($page['next'] === null) {
                $sync->finish($log, $page['tally']);

                return;
            }

            self::dispatch($log->id, $from->toIso8601String(), $to->toIso8601String(), $page['next'], $page['tally'])
                ->delay(now()->addMilliseconds($nvd->delayMilliseconds()));
        } catch (Throwable $e) {
            $sync->fail($log, $e);
        }
    }

    /** Timeout/worker mati: tutup log agar admin tahu dan bisa sync ulang. */
    public function failed(?Throwable $exception): void
    {
        $log = VulnerabilitySyncLog::find($this->logId);

        if ($log !== null && $log->status === VulnerabilitySyncLog::STATUS_RUNNING) {
            app(VulnerabilitySyncService::class)->fail($log, new VulnerabilitySyncException(
                'Job sinkronisasi berhenti (melebihi batas waktu atau worker mati). Silakan sinkronkan ulang.',
                previous: $exception,
            ));
        }
    }
}

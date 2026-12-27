<?php

namespace App\Console\Commands;

use App\Jobs\SyncVulnerabilitiesJob;
use App\Models\VulnerabilitySyncLog;
use App\Services\Vulnerabilities\VulnerabilitySyncService;
use Illuminate\Console\Command;

/**
 * PB011: sinkronisasi data kerentanan dari CISA KEV & NVD.
 * Dijalankan harian oleh scheduler (routes/console.php) atau manual.
 */
class SyncVulnerabilities extends Command
{
    protected $signature = 'vulnerabilities:sync
        {--source=* : Hanya sumber ini (cisa_kev, nvd); boleh diulang}
        {--queue : Masukkan ke antrean, bukan dijalankan langsung}';

    protected $description = 'Sinkronkan data kerentanan dari CISA KEV dan NVD';

    public function handle(VulnerabilitySyncService $sync): int
    {
        $sources = $this->option('source') ?: $sync->sources();

        if ($unknown = array_diff($sources, $sync->sources())) {
            $this->error('Sumber tidak dikenal: '.implode(', ', $unknown).'. Gunakan: '.implode(', ', $sync->sources()).'.');

            return self::INVALID;
        }

        $failed = false;

        foreach (array_unique($sources) as $source) {
            $log = $sync->begin($source);

            if ($log === null) {
                $this->warn("{$source}: sinkronisasi masih berjalan, dilewati.");

                continue;
            }

            if ($this->option('queue')) {
                SyncVulnerabilitiesJob::dispatch($log->id);
                $this->info("{$source}: dimasukkan ke antrean (log #{$log->id}).");

                continue;
            }

            $this->line("{$source}: menyinkronkan…");
            $log = $sync->run($log);

            if ($log->status === VulnerabilitySyncLog::STATUS_SUCCESS) {
                $this->info("{$source}: {$log->message}");
            } else {
                $failed = true;
                $this->error("{$source}: gagal. {$log->message}");
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}

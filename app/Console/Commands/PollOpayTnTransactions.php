<?php

namespace App\Console\Commands;

use App\Services\Opay\OpayTnPollingService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class PollOpayTnTransactions extends Command
{
    protected $signature = 'opay:poll-tn-transactions {--once : Run a single polling cycle and exit}';

    protected $description = 'Smart self-adjusting poller for OPay Query TN Transaction Records (starts at 5s and auto-tunes on rate limits)';

    private bool $shouldStop = false;

    public function handle(OpayTnPollingService $poller): int
    {
        $lock = Cache::lock('opay:poll-tn-transactions-lock', 120);
        if (! $lock->get()) {
            $this->warn('Another opay:poll-tn-transactions instance is already running.');

            return self::SUCCESS;
        }

        if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, function (): void {
                $this->shouldStop = true;
            });
            pcntl_signal(SIGINT, function (): void {
                $this->shouldStop = true;
            });
        }

        try {
            do {
                $lock->forceRelease();
                $lock = Cache::lock('opay:poll-tn-transactions-lock', 120);
                $lock->get();

                $startedAt = microtime(true);
                $result = $poller->pollCycle();
                $elapsed = microtime(true) - $startedAt;

                if ($result['new_transactions'] > 0 || $result['rate_limited']) {
                    $this->line(sprintf(
                        '[%s] polled=%d new=%d kafka=%d interval=%ds floor=%ds rate_limited=%s (%.2fs)',
                        now()->format('H:i:s'),
                        $result['terminals_polled'],
                        $result['new_transactions'],
                        $result['kafka_published'],
                        $result['interval_seconds'],
                        $result['safe_floor_seconds'],
                        $result['rate_limited'] ? 'YES' : 'no',
                        $elapsed,
                    ));
                }

                if ($this->option('once') || $this->shouldStop) {
                    break;
                }

                $targetInterval = max(5, (int) $result['interval_seconds']);
                if ($elapsed > $targetInterval && $result['terminals_polled'] > 0) {
                    Log::info('[OPay TN Poller] Polling cycle exceeded target interval', [
                        'elapsed_seconds' => round($elapsed, 2),
                        'target_interval_seconds' => $targetInterval,
                        'terminals_polled' => $result['terminals_polled'],
                    ]);
                }

                $sleepMicros = (int) max(0, ($targetInterval - $elapsed) * 1_000_000);
                if ($sleepMicros > 0) {
                    usleep($sleepMicros);
                }
            } while (! $this->shouldStop);
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Models\Stock;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ReconcileMissingStockImages extends Command
{
    protected $signature = 'stock:reconcile-images
                            {--dry-run : Report counts without requeuing images on PSGDC}
                            {--chunk=500 : Number of local_stock_ids per tunnel request (max 1000)}
                            {--cooldown=20 : Skip PSGDC stocks updated within this many minutes}';

    protected $description = 'Find stocks missing images in mystore and request PSGDC (via Cloudflare tunnel) to re-upload & sync them';

    public function handle(): int
    {
        $config = config('services.invoice_validation', []);
        $url = $config['requeue_missing_images_url'] ?? null;

        if (empty($config['enabled']) || empty($url)) {
            $this->warn('Tunnel integration is disabled or requeue_missing_images_url is not configured.');
            return Command::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');
        $chunkSize = min(1000, max(1, (int) $this->option('chunk')));
        $cooldown = max(0, (int) $this->option('cooldown'));

        $missingLocalIds = Stock::withoutGlobalScopes()
            ->whereNotNull('local_stock_id')
            ->where(function ($query) {
                $query->whereDoesntHave('stock_media')
                    ->orWhereHas('stock_media', function ($q) {
                        $q->whereDoesntHave('media');
                    });
            })
            ->pluck('local_stock_id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values();

        if ($missingLocalIds->isEmpty()) {
            $this->info('No stocks with missing images found in mystore.');
            return Command::SUCCESS;
        }

        $totals = [
            'missing_in_mystore' => $missingLocalIds->count(),
            'found_with_path' => 0,
            'missing_local_file' => 0,
            'already_queued' => 0,
            'skipped_cooldown' => 0,
            'requeued' => 0,
            'failed_chunks' => 0,
        ];

        $timeout = max(15, (int) ($config['timeout'] ?? 8));
        $connectTimeout = (int) ($config['connect_timeout'] ?? 3);

        foreach ($missingLocalIds->chunk($chunkSize) as $chunk) {
            try {
                $request = Http::acceptJson()
                    ->asJson()
                    ->connectTimeout($connectTimeout)
                    ->timeout($timeout);

                if (!empty($config['api_key'])) {
                    $request = $request->withHeaders(['X-API-KEY' => $config['api_key']]);
                }

                $response = $request->post($url, [
                    'local_stock_ids' => $chunk->values()->all(),
                    'dry_run' => $dryRun,
                    'cooldown_minutes' => $cooldown,
                ]);

                if (!$response->successful()) {
                    $totals['failed_chunks']++;
                    Log::warning('stock:reconcile-images tunnel returned HTTP ' . $response->status());
                    continue;
                }

                $data = $response->json('data', []);
                if (!is_array($data)) {
                    $totals['failed_chunks']++;
                    continue;
                }

                $totals['found_with_path'] += (int) ($data['found_with_path'] ?? 0);
                $totals['missing_local_file'] += (int) ($data['missing_local_file'] ?? 0);
                $totals['already_queued'] += (int) ($data['already_queued'] ?? 0);
                $totals['skipped_cooldown'] += (int) ($data['skipped_cooldown'] ?? 0);
                $totals['requeued'] += (int) ($data['requeued'] ?? 0);
            } catch (\Throwable $e) {
                $totals['failed_chunks']++;
                Log::warning('stock:reconcile-images tunnel error: ' . $e->getMessage());
            }
        }

        $summary = sprintf(
            'stock:reconcile-images (%s): missing_in_mystore=%d, found_with_path=%d, missing_local_file=%d, already_queued=%d, skipped_cooldown=%d, requeued=%d, failed_chunks=%d',
            $dryRun ? 'dry-run' : 'live',
            $totals['missing_in_mystore'],
            $totals['found_with_path'],
            $totals['missing_local_file'],
            $totals['already_queued'],
            $totals['skipped_cooldown'],
            $totals['requeued'],
            $totals['failed_chunks']
        );

        $this->info($summary);
        Log::info($summary);

        return $totals['failed_chunks'] > 0 && $totals['requeued'] === 0
            ? Command::FAILURE
            : Command::SUCCESS;
    }
}

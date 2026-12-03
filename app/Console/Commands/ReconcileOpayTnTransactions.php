<?php

namespace App\Console\Commands;

use App\Services\Opay\OpayTnPollingService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class ReconcileOpayTnTransactions extends Command
{
    protected $signature = 'opay:reconcile-tn-transactions {--days=2 : Number of days (1-7) ending today in Africa/Lagos to reconcile}';

    protected $description = 'Daily reconciliation of OPay TN transactions across enabled POS terminals';

    public function handle(OpayTnPollingService $poller): int
    {
        $days = max(1, min(7, (int) $this->option('days')));
        $end = CarbonImmutable::now((string) config('opay.tn_polling.timezone', 'Africa/Lagos'));
        $start = $end->subDays($days - 1);

        $result = $poller->reconcileRange($start, $end);

        $this->info(sprintf(
            'Reconciled %s..%s: terminals=%d new=%d kafka_published=%d errors=%d',
            $start->format('Ymd'),
            $end->format('Ymd'),
            $result['terminals_polled'],
            $result['new_transactions'],
            $result['kafka_published'],
            count($result['errors']),
        ));

        foreach ($result['errors'] as $err) {
            $this->error($err);
        }

        return $result['errors'] === [] ? self::SUCCESS : self::FAILURE;
    }
}

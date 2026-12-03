<?php

namespace App\Services\Opay;

use App\Models\OpayPosTerminal;
use App\Models\OpaySetting;
use App\Models\OpayTnTransaction;
use App\Services\Opay\Exceptions\OpayApiException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Smart, self-adjusting poller for OPay's Query TN Transaction Records API.
 *
 * - Polls every enabled `OpayPosTerminal` starting at 5 seconds.
 * - Automatically detects rate limits / transient errors (HTTP 429, 5xx, OPay 00003/10000,
 *   connection timeouts) and auto-adjusts both `poll_interval_seconds` (exponential backoff)
 *   and `poll_safe_floor_seconds` (learned safe interval) so future cycles avoid hitting
 *   OPay's rate limit again.
 * - Gently probes downward after sustained clean cycles, while respecting the learned safe floor.
 * - De-duplicates every record by `pay_no` and publishes unseen transactions to Kafka.
 */
class OpayTnPollingService
{
    public function __construct(
        private readonly OpayClient $client,
        private readonly OpayTnTransactionKafkaPublisher $publisher,
    ) {
    }

    /**
     * Run a single polling cycle across all eligible enabled POS terminals.
     *
     * @return array{
     *   skipped: bool,
     *   reason?: string,
     *   terminals_polled: int,
     *   new_transactions: int,
     *   kafka_published: int,
     *   rate_limited: bool,
     *   interval_seconds: int,
     *   safe_floor_seconds: int,
     *   requests_made: int,
     * }
     */
    public function pollCycle(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now($this->timezone());
        $settings = OpaySetting::current();

        if (! config('opay.tn_polling.enabled', true) || ! $settings->tn_polling_enabled) {
            return $this->summary(true, 'TN polling is disabled.', $settings);
        }

        if (! $settings->is_enabled || ! $settings->isConfigured()) {
            return $this->summary(true, 'OPay authentication is disabled or incomplete.', $settings);
        }

        if (! filled($settings->head_merchant_id)) {
            return $this->summary(true, 'Head Merchant ID is not configured in OPay Authentication Settings.', $settings);
        }

        // First retry any previously failed/pending Kafka deliveries
        $retriedKafka = $this->retryPendingKafkaDeliveries();

        $terminals = OpayPosTerminal::query()
            ->enabled()
            ->where(function ($q) use ($now): void {
                $q->whereNull('next_poll_at')->orWhere('next_poll_at', '<=', $now);
            })
            ->orderByRaw('CASE WHEN last_polled_at IS NULL THEN 0 ELSE 1 END')
            ->orderBy('last_polled_at')
            ->get();

        if ($terminals->isEmpty()) {
            return $this->summary(false, null, $settings, kafkaPublished: $retriedKafka);
        }

        $maxRequests = max(1, (int) config('opay.tn_polling.max_requests_per_cycle', 50));
        $requestsMade = 0;
        $terminalsPolled = 0;
        $newTransactions = 0;
        $kafkaPublished = $retriedKafka;
        $rateLimited = false;
        $rateLimitReason = null;
        $retryAfter = null;

        foreach ($terminals as $terminal) {
            if ($requestsMade >= $maxRequests) {
                Log::warning('[OPay TN Poller] Per-cycle request cap reached; remaining terminals will be polled first on next cycle.', [
                    'max_requests_per_cycle' => $maxRequests,
                    'terminals_polled' => $terminalsPolled,
                ]);
                break;
            }

            try {
                $result = $this->pollTerminal($terminal, $settings, $now, $maxRequests - $requestsMade);
                $requestsMade += $result['requests'];
                $terminalsPolled++;
                $newTransactions += $result['new_transactions'];
                $kafkaPublished += $result['kafka_published'];
            } catch (Throwable $e) {
                $requestsMade++;
                if ($this->isRateLimitOrTransientError($e)) {
                    $rateLimited = true;
                    $rateLimitReason = $e->getMessage();
                    if ($e instanceof OpayApiException && $e->retryAfterSeconds !== null) {
                        $retryAfter = max($retryAfter ?? 0, $e->retryAfterSeconds);
                    }
                    $this->markTerminalTransientError($terminal, $e->getMessage());
                    // Stop hammering OPay for the rest of this cycle once rate-limited.
                    break;
                }

                $this->markTerminalConfigFailure($terminal, $e->getMessage(), $now);
            }
        }

        $settings = $this->adjustPollingInterval($settings, $rateLimited, $rateLimitReason, $retryAfter, $terminalsPolled, $now);

        return $this->summary(
            skipped: false,
            reason: null,
            settings: $settings,
            terminalsPolled: $terminalsPolled,
            newTransactions: $newTransactions,
            kafkaPublished: $kafkaPublished,
            rateLimited: $rateLimited,
            requestsMade: $requestsMade,
        );
    }

    /**
     * Daily / manual reconciliation across a date range (up to 7 days) for all enabled terminals.
     *
     * @return array{terminals_polled: int, new_transactions: int, kafka_published: int, errors: array<int, string>}
     */
    public function reconcileRange(?CarbonImmutable $start = null, ?CarbonImmutable $end = null): array
    {
        $tz = $this->timezone();
        $end ??= CarbonImmutable::now($tz);
        $start ??= $end->subDay();

        // Clamp to OPay's 7-day inclusive limit
        if ($start->diffInDays($end) > 6) {
            $start = $end->subDays(6);
        }

        $settings = OpaySetting::current();
        if (! $settings->is_enabled || ! $settings->isConfigured() || ! filled($settings->head_merchant_id)) {
            return ['terminals_polled' => 0, 'new_transactions' => 0, 'kafka_published' => $this->retryPendingKafkaDeliveries(), 'errors' => ['OPay settings incomplete or disabled.']];
        }

        $startTime = $start->format('Ymd');
        $endTime = $end->format('Ymd');

        $terminalsPolled = 0;
        $newTransactions = 0;
        $kafkaPublished = $this->retryPendingKafkaDeliveries();
        $errors = [];

        foreach (OpayPosTerminal::query()->enabled()->get() as $terminal) {
            try {
                $res = $this->fetchDateWindow($terminal, $settings, $startTime, $endTime, 100);
                $terminalsPolled++;
                $newTransactions += $res['new_transactions'];
                $kafkaPublished += $res['kafka_published'];
            } catch (Throwable $e) {
                $errors[] = "{$terminal->name} ({$terminal->sn}): {$e->getMessage()}";
            }
        }

        return [
            'terminals_polled' => $terminalsPolled,
            'new_transactions' => $newTransactions,
            'kafka_published' => $kafkaPublished,
            'errors' => $errors,
        ];
    }

    /**
     * Poll a single terminal for today (plus yesterday if near midnight or backfilling after re-enable).
     *
     * @return array{requests: int, new_transactions: int, kafka_published: int}
     */
    public function pollTerminal(
        OpayPosTerminal $terminal,
        OpaySetting $settings,
        CarbonImmutable $now,
        int $budget = 20,
    ): array {
        [$startTime, $endTime] = $this->resolveDateWindow($terminal, $now);

        $res = $this->fetchDateWindow($terminal, $settings, $startTime, $endTime, $budget);

        $terminal->forceFill([
            'last_polled_at' => now(),
            'last_poll_status' => 'ok',
            'last_poll_error' => null,
            'next_poll_at' => null,
            'consecutive_poll_failures' => 0,
            'last_new_transaction_at' => $res['new_transactions'] > 0 ? now() : $terminal->last_new_transaction_at,
        ])->save();

        return $res;
    }

    /**
     * @return array{0: string, 1: string}
     */
    public function resolveDateWindow(OpayPosTerminal $terminal, CarbonImmutable $now): array
    {
        $tz = $this->timezone();
        $today = $now->setTimezone($tz);
        $endTime = $today->format('Ymd');
        $startDate = $today;

        // During the midnight grace window, include yesterday so transactions near 23:59 aren't missed.
        $graceMinutes = max(0, (int) config('opay.tn_polling.midnight_grace_minutes', 15));
        $minutesSinceMidnight = ($today->hour * 60) + $today->minute;
        if ($minutesSinceMidnight < $graceMinutes) {
            $startDate = $today->subDay();
        }

        // If the terminal was disabled/offline on an earlier day, backfill up to OPay's 7-day window.
        if ($terminal->last_polled_at !== null) {
            $lastPolledLocal = CarbonImmutable::instance($terminal->last_polled_at)->setTimezone($tz)->startOfDay();
            if ($lastPolledLocal->lt($startDate)) {
                $sevenDaysFloor = $today->subDays(6)->startOfDay();
                $startDate = $lastPolledLocal->lt($sevenDaysFloor) ? $sevenDaysFloor : $lastPolledLocal;
            }
        }

        return [$startDate->format('Ymd'), $endTime];
    }

    /**
     * Smart AIMD (Additive Increase / Multiplicative Backoff + Learned Safe Floor) interval tuning.
     */
    public function adjustPollingInterval(
        OpaySetting $settings,
        bool $rateLimited,
        ?string $rateLimitReason,
        ?int $retryAfterSeconds,
        int $terminalsPolled,
        CarbonImmutable $now,
    ): OpaySetting {
        $min = max(5, (int) config('opay.tn_polling.min_interval_seconds', 5));
        $base = max($min, (int) config('opay.tn_polling.base_interval_seconds', 5));
        $max = max($base, (int) config('opay.tn_polling.max_interval_seconds', 300));
        $recoveryCycles = max(1, (int) config('opay.tn_polling.recovery_clean_cycles', 20));
        $floorDecaySeconds = max(60, (int) config('opay.tn_polling.floor_decay_seconds', 3600));

        $current = max($min, (int) ($settings->poll_interval_seconds ?: $base));
        $floor = max($min, (int) ($settings->poll_safe_floor_seconds ?: $base));
        $cleanStreak = (int) ($settings->poll_consecutive_successes ?? 0);
        $hits = (int) ($settings->poll_rate_limit_hits ?? 0);

        if ($rateLimited) {
            $hits++;
            $cleanStreak = 0;

            // Raise the learned safe floor if we hit a rate limit at or near the current floor,
            // so future recovery settles above OPay's throttle threshold instead of hitting it repeatedly.
            $newFloor = $floor;
            if ($current <= $floor + 2 || $hits >= 2) {
                $step = max(2, (int) ceil($current * 0.25));
                $newFloor = min($max, max($floor, $current + $step));
            }

            $backedOff = max($current * 2, $newFloor, $retryAfterSeconds ?? 0);
            $newInterval = min($max, max($min, $backedOff));

            $reason = sprintf(
                'Auto-adjusted %ds -> %ds (safe floor: %ds) after rate-limit/transient error: %s',
                $current,
                $newInterval,
                $newFloor,
                mb_substr((string) $rateLimitReason, 0, 220),
            );

            Log::warning('[OPay TN Poller] ' . $reason);

            if ($settings->exists) {
                $settings->forceFill([
                    'poll_interval_seconds' => $newInterval,
                    'poll_safe_floor_seconds' => $newFloor,
                    'poll_consecutive_successes' => 0,
                    'poll_rate_limit_hits' => $hits,
                    'poll_last_rate_limited_at' => now(),
                    'poll_auto_adjusted_reason' => $reason,
                ])->save();
            } else {
                $settings->poll_interval_seconds = $newInterval;
                $settings->poll_safe_floor_seconds = $newFloor;
                $settings->poll_consecutive_successes = 0;
                $settings->poll_rate_limit_hits = $hits;
                $settings->poll_auto_adjusted_reason = $reason;
            }

            return $settings;
        }

        if ($terminalsPolled === 0) {
            return $settings;
        }

        $cleanStreak++;
        $newInterval = $current;
        $newFloor = $floor;
        $reason = $settings->poll_auto_adjusted_reason;

        // Recover downward toward the learned safe floor after N consecutive clean cycles.
        if ($current > $floor && $cleanStreak >= $recoveryCycles) {
            $stepDown = max(1, (int) floor(($current - $floor) / 2));
            $newInterval = max($floor, $current - $stepDown);
            $cleanStreak = 0;
            $reason = sprintf(
                'Recovered interval %ds -> %ds after %d clean cycles (safe floor: %ds).',
                $current,
                $newInterval,
                $recoveryCycles,
                $floor,
            );
        } elseif ($current === $floor && $floor > $base && $cleanStreak >= $recoveryCycles) {
            // Only probe below the learned safe floor if a long quiet window has elapsed since the last rate limit.
            $lastHit = $settings->poll_last_rate_limited_at
                ? CarbonImmutable::instance($settings->poll_last_rate_limited_at)
                : null;

            if ($lastHit === null || $lastHit->diffInSeconds($now) >= $floorDecaySeconds) {
                $newFloor = max($base, $floor - 1);
                $newInterval = $newFloor;
                $cleanStreak = 0;
                $reason = sprintf(
                    'Long-term stability: gently lowered safe floor %ds -> %ds.',
                    $floor,
                    $newFloor,
                );
            }
        }

        if ($settings->exists) {
            $settings->forceFill([
                'poll_interval_seconds' => $newInterval,
                'poll_safe_floor_seconds' => $newFloor,
                'poll_consecutive_successes' => $cleanStreak,
                'poll_auto_adjusted_reason' => $reason,
            ])->save();
        } else {
            $settings->poll_interval_seconds = $newInterval;
            $settings->poll_safe_floor_seconds = $newFloor;
            $settings->poll_consecutive_successes = $cleanStreak;
            $settings->poll_auto_adjusted_reason = $reason;
        }

        return $settings;
    }

    public function isRateLimitOrTransientError(Throwable $e): bool
    {
        if ($e instanceof OpayApiException) {
            return $e->isRateLimitOrTransient();
        }

        if ($e instanceof ConnectionException) {
            return true;
        }

        return false;
    }

    /**
     * @return array{requests: int, new_transactions: int, kafka_published: int}
     */
    private function fetchDateWindow(
        OpayPosTerminal $terminal,
        OpaySetting $settings,
        string $startTime,
        string $endTime,
        int $budget,
    ): array {
        $pageSize = max(1, min(100, (int) config('opay.tn_polling.page_size', 100)));
        $pageNum = 1;
        $requests = 0;
        $newTransactions = 0;
        $kafkaPublished = 0;

        do {
            if ($requests >= $budget) {
                break;
            }

            $response = $this->client->usingSettings($settings)->queryTnTransactionRecords(
                tn: $terminal->tn,
                sn: $terminal->sn,
                startTime: $startTime,
                endTime: $endTime,
                merchantId: $terminal->merchant_id,
                headMerchantId: $settings->head_merchant_id,
                pageNum: $pageNum,
                pageSize: $pageSize,
                ignoreEnabledFlag: true,
            );
            $requests++;

            $data = is_array($response['data'] ?? null) ? $response['data'] : [];
            $records = is_array($data['records'] ?? null) ? $data['records'] : [];

            foreach ($records as $record) {
                if (! is_array($record) || empty($record['payNo'])) {
                    continue;
                }

                $payNo = (string) $record['payNo'];
                if (OpayTnTransaction::query()->where('pay_no', $payNo)->exists()) {
                    continue;
                }

                $tx = OpayTnTransaction::create([
                    'opay_pos_terminal_id' => $terminal->id,
                    'pos_local_id' => $terminal->local_id,
                    'local_user_id' => $terminal->local_user_id,
                    'user_name' => $terminal->user_name,
                    'pay_no' => $payNo,
                    'order_no' => isset($record['orderNo']) ? (string) $record['orderNo'] : null,
                    'out_order_no' => isset($record['outOrderNo']) ? (string) $record['outOrderNo'] : null,
                    'head_merchant_id' => isset($record['headMerchantId']) ? (string) $record['headMerchantId'] : $settings->head_merchant_id,
                    'merchant_id' => isset($record['merchantId']) ? (string) $record['merchantId'] : $terminal->merchant_id,
                    'sn' => isset($record['sn']) ? (string) $record['sn'] : $terminal->sn,
                    'tn' => isset($record['tn']) ? (string) $record['tn'] : $terminal->tn,
                    'status' => isset($record['status']) ? (string) $record['status'] : 'SUCCESS',
                    'amount' => isset($record['amount']) ? (string) $record['amount'] : null,
                    'currency' => isset($record['currency']) ? (string) $record['currency'] : 'NGN',
                    'sender_name' => isset($record['senderName']) ? (string) $record['senderName'] : null,
                    'sender_bank' => isset($record['senderBank']) ? (string) $record['senderBank'] : null,
                    'sender_account' => isset($record['senderAccount']) ? (string) $record['senderAccount'] : null,
                    'recipient_name' => isset($record['recipientName']) ? (string) $record['recipientName'] : null,
                    'receipt_bank' => isset($record['receiptBank']) ? (string) $record['receiptBank'] : null,
                    'receipt_account' => isset($record['receiptAccount']) ? (string) $record['receiptAccount'] : null,
                    'remark' => isset($record['remark']) ? (string) $record['remark'] : null,
                    'transaction_time' => isset($record['transactionTime']) ? (string) $record['transactionTime'] : null,
                    'completed_time' => isset($record['completedTime']) ? (string) $record['completedTime'] : null,
                    'rrn' => isset($record['rrn']) ? (string) $record['rrn'] : null,
                    'raw_payload' => $record,
                ]);

                $newTransactions++;
                if ($this->publisher->publish($tx)) {
                    $kafkaPublished++;
                }
            }

            $hasMore = (bool) ($data['hasMore'] ?? false);
            $pageNum++;
        } while ($hasMore);

        return [
            'requests' => $requests,
            'new_transactions' => $newTransactions,
            'kafka_published' => $kafkaPublished,
        ];
    }

    private function retryPendingKafkaDeliveries(): int
    {
        $pending = OpayTnTransaction::query()
            ->where(function ($q): void {
                $q->whereNull('kafka_status')->orWhere('kafka_status', 'failed');
            })
            ->orderBy('id')
            ->limit(50)
            ->get();

        $published = 0;
        foreach ($pending as $tx) {
            if ($this->publisher->publish($tx)) {
                $published++;
            }
        }

        return $published;
    }

    private function markTerminalTransientError(OpayPosTerminal $terminal, string $error): void
    {
        $terminal->forceFill([
            'last_polled_at' => now(),
            'last_poll_status' => 'rate_limited',
            'last_poll_error' => mb_substr($error, 0, 1000),
        ])->save();
    }

    private function markTerminalConfigFailure(OpayPosTerminal $terminal, string $error, CarbonImmutable $now): void
    {
        $failures = (int) $terminal->consecutive_poll_failures + 1;
        $backoffSeconds = min(300, (int) (10 * (2 ** min(5, $failures - 1))));

        Log::warning('[OPay TN Poller] Terminal poll failed (per-terminal backoff)', [
            'terminal_id' => $terminal->id,
            'sn' => $terminal->sn,
            'tn' => $terminal->tn,
            'backoff_seconds' => $backoffSeconds,
            'error' => $error,
        ]);

        $terminal->forceFill([
            'last_polled_at' => now(),
            'last_poll_status' => 'error',
            'last_poll_error' => mb_substr($error, 0, 1000),
            'consecutive_poll_failures' => $failures,
            'next_poll_at' => $now->addSeconds($backoffSeconds),
        ])->save();
    }

    private function timezone(): string
    {
        return (string) config('opay.tn_polling.timezone', 'Africa/Lagos');
    }

    private function summary(
        bool $skipped,
        ?string $reason,
        OpaySetting $settings,
        int $terminalsPolled = 0,
        int $newTransactions = 0,
        int $kafkaPublished = 0,
        bool $rateLimited = false,
        int $requestsMade = 0,
    ): array {
        return [
            'skipped' => $skipped,
            'reason' => $reason,
            'terminals_polled' => $terminalsPolled,
            'new_transactions' => $newTransactions,
            'kafka_published' => $kafkaPublished,
            'rate_limited' => $rateLimited,
            'interval_seconds' => (int) ($settings->poll_interval_seconds ?: config('opay.tn_polling.base_interval_seconds', 5)),
            'safe_floor_seconds' => (int) ($settings->poll_safe_floor_seconds ?: config('opay.tn_polling.base_interval_seconds', 5)),
            'requests_made' => $requestsMade,
        ];
    }
}

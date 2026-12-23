<?php

namespace App\Console\Commands;

use App\Models\Coupon;
use App\Models\CouponUsageHistory;
use App\Models\Order;
use App\Models\OrderTotalOrder;
use App\Models\VoucherCode;
use App\Services\Order\CreateOrderService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RestoreMissingOrderCoupons extends Command
{
    protected $signature = 'orders:restore-missing-coupons
                            {--from= : Start date inclusive (YYYY-MM-DD, checks order_date / created_at)}
                            {--to= : End date inclusive (YYYY-MM-DD, checks order_date / created_at)}
                            {--order= : Restore a single specific order ID}
                            {--dry-run : Preview affected orders without modifying the database}
                            {--sync-kafka : Push orderItemChanged to Kafka for open/unpaid restored orders}';

    protected $description = 'Restore OrderBased/eligible coupons & vouchers that were removed from order_total_orders during order editing';

    public function handle(): int
    {
        $fromOpt = $this->option('from');
        $toOpt = $this->option('to');
        $orderIdOpt = $this->option('order');
        $dryRun = (bool) $this->option('dry-run');
        $syncKafka = (bool) $this->option('sync-kafka');

        $fromDate = null;
        $toDate = null;

        try {
            if (!empty($fromOpt)) {
                $fromDate = Carbon::parse($fromOpt)->startOfDay();
            }
            if (!empty($toOpt)) {
                $toDate = Carbon::parse($toOpt)->endOfDay();
            }
        } catch (\Throwable $e) {
            $this->error('Invalid --from or --to date format. Use YYYY-MM-DD.');
            return Command::FAILURE;
        }

        if ($fromDate && $toDate && $fromDate->gt($toDate)) {
            $this->error('--from date cannot be after --to date.');
            return Command::FAILURE;
        }

        $query = Order::query()
            ->with(['order_products', 'order_total_orders', 'status'])
            ->whereDoesntHave('order_total_orders', function ($q) {
                $q->whereNotNull('discount_id');
            });

        if (!empty($orderIdOpt)) {
            $query->where('id', (int) $orderIdOpt);
        }

        if ($fromDate && $toDate) {
            $query->whereRaw('COALESCE(order_date, created_at) BETWEEN ? AND ?', [$fromDate, $toDate]);
        } elseif ($fromDate) {
            $query->whereRaw('COALESCE(order_date, created_at) >= ?', [$fromDate]);
        } elseif ($toDate) {
            $query->whereRaw('COALESCE(order_date, created_at) <= ?', [$toDate]);
        }

        $orders = $query->orderBy('id')->get();

        if ($orders->isEmpty()) {
            $this->info('No orders with missing coupons/vouchers found for the given criteria.');
            return Command::SUCCESS;
        }

        $closedStatuses = array_values(array_filter([
            status('Paid'),
            status('Dispatched'),
            status('Complete'),
            status('Cancelled'),
        ]));

        $rows = [];
        $restoredCount = 0;
        $skippedCount = 0;
        $kafkaSyncedCount = 0;

        foreach ($orders as $order) {
            [$discountModel, $discountType, $info, $source] = $this->resolveLostDiscount($order);

            if (!$discountModel) {
                $skippedCount++;
                continue;
            }

            $subTotal = (float) $order->order_products->sum(fn ($item) => (float) $item->quantity * (float) $item->price);

            // General coupons/vouchers must still meet the current order subtotal minimum
            if (
                $discountModel->coupon_type !== 'OrderBased'
                && (float) $discountModel->minimum_amount > 0
                && $subTotal < (float) $discountModel->minimum_amount
            ) {
                $skippedCount++;
                continue;
            }

            $nonDiscountTotal = (float) $order->order_total_orders->sum('value');
            $remainingTotal = max(0.0, $nonDiscountTotal);

            if ($discountModel->type === 'Percentage') {
                $deduction = (float) ceil(($discountModel->type_value / 100) * $subTotal);
            } else {
                $deduction = (float) $discountModel->type_value;
            }

            if ($deduction > $remainingTotal) {
                $deduction = $remainingTotal;
            }

            $newTotal = max(0.0, $nonDiscountTotal - $deduction);
            $appendName = $discountModel->type === 'Percentage'
                ? $discountModel->type_value . '%'
                : money($discountModel->type_value);
            $rowName = $info['name'] ?? ($discountModel->name . '[' . $discountModel->code . '] ' . $appendName);

            $rows[] = [
                $order->id,
                $order->order_id ?? '-',
                $order->order_date ? Carbon::parse($order->order_date)->toDateString() : optional($order->created_at)->toDateString(),
                $order->status->name ?? $order->status_id,
                $discountModel->code,
                $source,
                money($subTotal),
                money((float) $order->total),
                money(-$deduction),
                money($newTotal),
            ];

            if (!$dryRun) {
                DB::transaction(function () use ($order, $rowName, $deduction, $discountModel, $discountType, $newTotal, $source) {
                    OrderTotalOrder::create([
                        'order_id' => $order->id,
                        'order_total_id' => null,
                        'name' => $rowName,
                        'value' => -$deduction,
                        'discount_id' => $discountModel->id,
                        'discount_type' => $discountType,
                    ]);

                    if ($source === 'usage_history' && empty($order->coupon_information)) {
                        $order->coupon_information = [
                            'name' => $rowName,
                            'id' => $discountModel->id,
                            'amount' => -$deduction,
                            'amount_formatted' => money(-$deduction),
                            'type' => 'Discount',
                            'discount_id' => $discountModel->id,
                            'discount_type' => 'Coupon',
                        ];
                    }

                    $order->total = $newTotal;
                    $order->save();
                });

                if ($syncKafka && !in_array((int) $order->status_id, $closedStatuses, true)) {
                    (new CreateOrderService())->orderItemChanged($order->fresh());
                    $kafkaSyncedCount++;
                }
            }

            $restoredCount++;
        }

        if (!empty($rows)) {
            $this->table(
                ['ID', 'Order #', 'Date', 'Status', 'Code', 'Source', 'SubTotal', 'Old Total', 'Restored Discount', 'New Total'],
                $rows
            );
        }

        $mode = $dryRun ? 'DRY RUN' : 'RESTORED';
        $this->info("[{$mode}] Matched: {$restoredCount}, Skipped: {$skippedCount}, Kafka synced: {$kafkaSyncedCount}");

        return Command::SUCCESS;
    }

    /**
     * Resolve the lost coupon/voucher from either:
     *  1. orders.coupon_information / orders.voucher_information
     *  2. coupon_usage_histories matched by customer + app_id within ±120s of order.created_at
     *
     * @return array{0: Coupon|VoucherCode|null, 1: string, 2: array, 3: string}
     */
    private function resolveLostDiscount(Order $order): array
    {
        $isVoucher = empty($order->coupon_information) && !empty($order->voucher_information);
        $info = $isVoucher ? $order->voucher_information : $order->coupon_information;

        if (is_string($info)) {
            $info = json_decode($info, true);
        }

        if (is_array($info) && !empty($info)) {
            $discountType = $isVoucher ? 'Voucher' : 'Coupon';
            $discountId = $info['discount_id'] ?? $info['id'] ?? null;
            if ($discountId) {
                $model = $discountType === 'Voucher'
                    ? VoucherCode::find($discountId)
                    : Coupon::find($discountId);
                if ($model) {
                    return [$model, $discountType, $info, 'order_column'];
                }
            }
        }

        // Fallback: match CouponUsageHistory created alongside the order
        if ($order->customer_id && $order->customer_type && $order->created_at) {
            $windowStart = $order->created_at->copy()->subSeconds(120);
            $windowEnd = $order->created_at->copy()->addSeconds(120);

            $usage = CouponUsageHistory::query()
                ->where('user_type_id', $order->customer_id)
                ->where('user_type_type', $order->customer_type)
                ->when($order->app_id, fn ($q) => $q->where('app_id', $order->app_id))
                ->where(function ($q) use ($windowStart, $windowEnd) {
                    $q->whereBetween('use_date', [$windowStart, $windowEnd])
                        ->orWhereBetween('created_at', [$windowStart, $windowEnd]);
                })
                ->orderByDesc('id')
                ->first();

            if ($usage && $usage->coupon_id) {
                $coupon = Coupon::find($usage->coupon_id);
                if ($coupon) {
                    return [$coupon, 'Coupon', [], 'usage_history'];
                }
            }
        }

        return [null, '', [], ''];
    }
}

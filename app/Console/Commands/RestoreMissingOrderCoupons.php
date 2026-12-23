<?php

namespace App\Console\Commands;

use App\Models\Coupon;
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
            ->where(function ($q) {
                $q->where(function ($cq) {
                    $cq->whereNotNull('coupon_information')
                        ->where('coupon_information', '!=', '')
                        ->where('coupon_information', '!=', 'null')
                        ->where('coupon_information', '!=', '{}')
                        ->where('coupon_information', '!=', '[]');
                })->orWhere(function ($vq) {
                    $vq->whereNotNull('voucher_information')
                        ->where('voucher_information', '!=', '')
                        ->where('voucher_information', '!=', 'null')
                        ->where('voucher_information', '!=', '{}')
                        ->where('voucher_information', '!=', '[]');
                });
            })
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
            $isVoucher = empty($order->coupon_information) && !empty($order->voucher_information);
            $discountType = $isVoucher ? 'Voucher' : 'Coupon';
            $info = $isVoucher ? $order->voucher_information : $order->coupon_information;

            if (is_string($info)) {
                $info = json_decode($info, true);
            }

            if (!is_array($info) || empty($info)) {
                $skippedCount++;
                continue;
            }

            $discountId = $info['discount_id'] ?? $info['id'] ?? null;
            if (!$discountId) {
                $skippedCount++;
                continue;
            }

            $discountModel = $discountType === 'Voucher'
                ? VoucherCode::find($discountId)
                : Coupon::find($discountId);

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
                money($subTotal),
                money((float) $order->total),
                money(-$deduction),
                money($newTotal),
            ];

            if (!$dryRun) {
                DB::transaction(function () use ($order, $rowName, $deduction, $discountModel, $discountType, $newTotal) {
                    OrderTotalOrder::create([
                        'order_id' => $order->id,
                        'order_total_id' => null,
                        'name' => $rowName,
                        'value' => -$deduction,
                        'discount_id' => $discountModel->id,
                        'discount_type' => $discountType,
                    ]);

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
                ['ID', 'Order #', 'Date', 'Status', 'Code', 'SubTotal', 'Old Total', 'Restored Discount', 'New Total'],
                $rows
            );
        }

        $mode = $dryRun ? 'DRY RUN' : 'RESTORED';
        $this->info("[{$mode}] Matched: {$restoredCount}, Skipped: {$skippedCount}, Kafka synced: {$kafkaSyncedCount}");

        return Command::SUCCESS;
    }
}

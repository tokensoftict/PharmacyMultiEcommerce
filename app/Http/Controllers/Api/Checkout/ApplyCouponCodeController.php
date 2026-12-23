<?php

namespace App\Http\Controllers\Api\Checkout;

use App\Classes\ApplicationEnvironment;
use App\Http\Controllers\ApiController;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\VoucherCode;
use App\Services\LocalSystem\CustomerPurchaseSummaryClient;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response as ResponseAlias;


class ApplyCouponCodeController extends ApiController
{

    public function __invoke(Request $request): JsonResponse
    {
        $checkoutUser = getApplicationModel();

        if (!$checkoutUser) {
            return $this->sendErrorResponse("Application user error, Please restart the application to complete your checkout", ResponseAlias::HTTP_UNPROCESSABLE_ENTITY);
        }


        if(strtolower($request->get('code')) == "gdcxmas") {
            return $this->sendErrorResponse('This coupon has reached its maximum overall usage limit.', ResponseAlias::HTTP_UNPROCESSABLE_ENTITY);
        }

        $userGroup = $checkoutUser->customer_group_id;
        $userType = $checkoutUser->customer_type_id;
        $cartTotal = $checkoutUser->calculateShoppingCartTotal();

        $discount = NULL;
        $discountType = "";

        $voucher = VoucherCode::where('app_id', ApplicationEnvironment::$id)->where('code', $request->get('code'));
        $coupon = Coupon::where('app_id', ApplicationEnvironment::$id)->where('code', $request->get('code'));


        if ($voucher->count() > 0) {
            $discountType = "Voucher";
            $discount = $voucher->first();

        } elseif ($coupon->count() > 0) {
            $discountType = "Coupon";
            $discount = $coupon->first();

        } else {
            return $this->sendErrorResponse("Invalid Coupon or Voucher Code, Please check code and try again", ResponseAlias::HTTP_UNPROCESSABLE_ENTITY);
        }

        if (!$discount) {
            return $this->sendErrorResponse("Invalid Coupon or Voucher Code, Please check code and try again", ResponseAlias::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($discount->status_id == status("Pending")) {
            return $this->sendErrorResponse("Invalid Coupon or Voucher Code, Please check code and try again", ResponseAlias::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($discount->customer_type_id != NULL) {

            if ($discount->customer_type_id != $userType) {

                return $this->sendErrorResponse("Invalid Coupon or Voucher Code, Please check code and try again", ResponseAlias::HTTP_UNPROCESSABLE_ENTITY);
            }

        }


        if ($discount->customer_group_id != NULL) {

            if ($discount->customer_group_id != $userGroup) {

                return $this->sendErrorResponse('Invalid Coupon or Voucher Code, Please check code and try again', ResponseAlias::HTTP_UNPROCESSABLE_ENTITY);

            }
        }


        //now check if coupon is in a valid date range
        $now = now()->startOfDay();
        $valid_from = \Carbon\Carbon::parse($discount->valid_from)->startOfDay();
        $valid_to = \Carbon\Carbon::parse($discount->valid_to)->startOfDay();

        if ($now->lt($valid_from)) {
            return $this->sendErrorResponse('Invalid Coupon or Voucher Code, Please check code and try again', ResponseAlias::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($now->gt($valid_to)) {
            return $this->sendErrorResponse('Invalid Coupon or Voucher Code, Please check code and try again', ResponseAlias::HTTP_UNPROCESSABLE_ENTITY);
        }


        //check if the coupon is for specific customer
        $targetedUserId = ($discountType === "Voucher") ? $discount->customer_id : $discount->users_id;

        if ($discount->customer_type_id != NULL && $targetedUserId != NULL) {
            if ($checkoutUser->id != $targetedUserId) {
                return $this->sendErrorResponse('Invalid Coupon or Voucher Code, Please check code and try again', ResponseAlias::HTTP_UNPROCESSABLE_ENTITY);
            }
        }


        if ($discountType === "Voucher") {
            if ($discount->usage_status != "NOT-USED") {
                return $this->sendErrorResponse('Invalid Coupon or Voucher Code, Please check code and try again', ResponseAlias::HTTP_UNPROCESSABLE_ENTITY);
            }

            // Minimum Amount Validation
            if ($discount->minimum_amount > 0 && $discount->coupon_type !== 'OrderBased') {
                if ($cartTotal < $discount->minimum_amount) {
                    return $this->sendErrorResponse('Your shopping cart total must be ' . money($discount->minimum_amount) . ' or more to use this voucher.', ResponseAlias::HTTP_UNPROCESSABLE_ENTITY);
                }
            }

            // Voucher Specific Stock Validation (from Parent Voucher)
            if ($discount->voucherStocks()->exists()) {
                $allowedStockIds = $discount->voucherStocks()->pluck('local_stock_id')->toArray();
                $cartItems = $checkoutUser->getCart();

                if ($cartItems->isEmpty()) {
                    return $this->sendErrorResponse('Your Shopping cart is empty!', ResponseAlias::HTTP_UNPROCESSABLE_ENTITY);
                }

                foreach ($cartItems as $item) {
                    if (!in_array($item->local_stock_id, $allowedStockIds)) {
                        return $this->sendErrorResponse('This voucher is only valid for specific products. Your cart contains items that are not eligible.', ResponseAlias::HTTP_UNPROCESSABLE_ENTITY);
                    }
                }
            }
        }


        if ($discountType == "Coupon") {

            // Minimum Amount Validation
            if ($discount->minimum_amount > 0 && $discount->coupon_type !== 'OrderBased') {

                if ($cartTotal === 0)
                    return $this->sendErrorResponse('Your Shopping cart is empty!', ResponseAlias::HTTP_UNPROCESSABLE_ENTITY);

                if ($cartTotal < $discount->minimum_amount) {
                    return $this->sendErrorResponse('Your shopping cart total must be ' . money($discount->minimum_amount) . ' or more to use this coupon.', ResponseAlias::HTTP_UNPROCESSABLE_ENTITY);
                }
            }

            // Specific Stock Validation
            if ($discount->couponStocks()->exists()) {
                $allowedStockIds = $discount->couponStocks()->pluck('local_stock_id')->toArray();
                $cartItems = $checkoutUser->getCart(); // Returns collection of Stock objects from ApplicationUserCheckoutTrait

                if ($cartItems->isEmpty()) {
                    return $this->sendErrorResponse('Your Shopping cart is empty!', ResponseAlias::HTTP_UNPROCESSABLE_ENTITY);
                }

                foreach ($cartItems as $item) {
                    if (!in_array($item->local_stock_id, $allowedStockIds)) {
                        return $this->sendErrorResponse('This coupon is only valid for specific products. Your cart contains items that are not eligible.', ResponseAlias::HTTP_UNPROCESSABLE_ENTITY);
                    }
                }
            }

            if (!empty($discount->max_overall_usage) && $discount->max_overall_usage > 0) {
                $overallCount = $discount->couponUsageHistories()->count();

                if ($overallCount >= $discount->max_overall_usage) {
                    return $this->sendErrorResponse('This coupon has reached its maximum overall usage limit.', ResponseAlias::HTTP_UNPROCESSABLE_ENTITY);
                }
            }

            $count = $discount->couponUsageHistories()->where('user_type_id', $checkoutUser->id)->where('user_type_type', get_class($checkoutUser))->count();

            if ($count > 0 and $count >= $discount->noofuse) {
                return $this->sendErrorResponse("You have reached the maximum usage allowed for this coupon $count >= $discount->noofuse", ResponseAlias::HTTP_UNPROCESSABLE_ENTITY);
            }

        }

        // Total Orders Sum Condition Validation (OrderBased Coupon / Voucher)
        if ($discount->coupon_type === 'OrderBased') {
            $orderBasedError = $this->validateOrderBasedEligibility($discount, $discountType, $checkoutUser);

            if ($orderBasedError !== null) {
                return $this->sendErrorResponse($orderBasedError, ResponseAlias::HTTP_UNPROCESSABLE_ENTITY);
            }
        }


        //all validation has been check lets apply the coupon
        if ($discount->type == 'Percentage') {
            $value = ($discount->type_value / 100) * $cartTotal;
            $value = ceil($value);
            $value = -$value;

        } else {
            $value = $discount->type_value;
            if ($value > $cartTotal) {
                $value = $cartTotal;
            }
            $value = -$value;
        }

        $append_name = ($discount->type == "Percentage" ? $discount->type_value . "%" : money($discount->type_value));

        $order_total = [
            'name' => $discount->name . '[' . $discount->code . '] ' . $append_name,
            'id' => $discount->id,
            'disabled' => true,
            'autocheck' => true,
            'amount' => $value,
            'amount_formatted' => money($value),
            'type' => 'Discount',
            'discount_id' => $discount->id,
            'discount_type' => $discountType
        ];

        $checkoutUser->saveCouponData($order_total);

        return $this->sendSuccessMessageResponse("Code has been applied successfully!!..");
    }

    /**
     * OrderBased discounts require the customer to have spent at least `minimum_amount`
     * between `order_valid_from` and `order_valid_to`.
     *
     * The spend comes from the local system (PSGDC) via the Cloudflare tunnel, because it
     * holds both in-store invoices and online orders. If the tunnel is unavailable we fall
     * back to the customer's online orders in mystore.
     *
     * @return string|null Error message, or null when the customer is eligible.
     */
    private function validateOrderBasedEligibility($discount, string $discountType, $checkoutUser): ?string
    {
        $label = strtolower($discountType);

        if (empty($discount->order_valid_from) || empty($discount->order_valid_to)) {
            return "This {$label} is not configured correctly. Please contact support.";
        }

        $fromDate = Carbon::parse($discount->order_valid_from)->startOfDay();
        $toDate = Carbon::parse($discount->order_valid_to)->endOfDay();

        if ($fromDate->gt($toDate)) {
            return "This {$label} is not configured correctly. Please contact support.";
        }

        $minimum = (float) $discount->minimum_amount;
        if ($minimum <= 0) {
            return null;
        }

        $spent = app(CustomerPurchaseSummaryClient::class)
            ->getTotal($checkoutUser, $fromDate, $toDate, $this->localSystemDepartments());

        if ($spent === null) {
            $spent = $this->localOrdersTotal($checkoutUser, $fromDate, $toDate);
        }

        $soFar = now()->gt($toDate) ? 'in that period was' : 'so far is';

        if ($spent >= $minimum) {
            if ($discountType === 'Coupon') {
                $higherTier = $this->findMatchingOrderBasedCoupon($discount, $checkoutUser, $spent, $minimum);

                if ($higherTier) {
                    return "Your total order purchases between {$fromDate->format('Y-m-d')} and "
                        . "{$toDate->format('Y-m-d')} {$soFar} " . money($spent)
                        . ", which exceeds the tier for this coupon. Please use coupon "
                        . $this->formatCouponSuggestion($higherTier) . ' instead.';
                }
            }

            return null;
        }

        $message = "To apply this {$label}, your total order purchases between {$fromDate->format('Y-m-d')} and "
            . "{$toDate->format('Y-m-d')} must be at least " . money($minimum)
            . ". Your total order purchases {$soFar} " . money($spent) . '.';

        if ($discountType === 'Coupon') {
            $eligibleCoupon = $this->findMatchingOrderBasedCoupon($discount, $checkoutUser, $spent);

            if ($eligibleCoupon) {
                $message .= ' Please use coupon ' . $this->formatCouponSuggestion($eligibleCoupon) . ' instead.';
            }
        }

        return $message;
    }

    /**
     * Find the highest-tier active OrderBased coupon (same purchase window and
     * customer profile) that the customer's spend qualifies for.
     *
     * When `$strictlyAboveMinimum` is provided, only coupons with a higher
     * `minimum_amount` than the attempted coupon are considered.
     */
    private function findMatchingOrderBasedCoupon(
        $currentCoupon,
        $checkoutUser,
        float $spent,
        ?float $strictlyAboveMinimum = null
    ): ?Coupon {
        $today = now()->toDateString();
        $orderFrom = Carbon::parse($currentCoupon->order_valid_from)->toDateString();
        $orderTo = Carbon::parse($currentCoupon->order_valid_to)->toDateString();
        $userType = $checkoutUser->customer_type_id ?? null;
        $userGroup = $checkoutUser->customer_group_id ?? null;

        $candidates = Coupon::query()
            ->where('app_id', ApplicationEnvironment::$id)
            ->where('coupon_type', 'OrderBased')
            ->where('id', '!=', $currentCoupon->id)
            ->where('status_id', '!=', status('Pending'))
            ->whereDate('valid_from', '<=', $today)
            ->whereDate('valid_to', '>=', $today)
            ->whereDate('order_valid_from', $orderFrom)
            ->whereDate('order_valid_to', $orderTo)
            ->where('minimum_amount', '>', 0)
            ->where('minimum_amount', '<=', $spent)
            ->when($strictlyAboveMinimum !== null, fn ($q) => $q->where('minimum_amount', '>', $strictlyAboveMinimum))
            ->where(function ($q) use ($userType) {
                $q->whereNull('customer_type_id');
                if ($userType !== null) {
                    $q->orWhere('customer_type_id', $userType);
                }
            })
            ->where(function ($q) use ($userGroup) {
                $q->whereNull('customer_group_id');
                if ($userGroup !== null) {
                    $q->orWhere('customer_group_id', $userGroup);
                }
            })
            ->where(function ($q) use ($checkoutUser) {
                $q->whereNull('customer_type_id')
                    ->orWhereNull('users_id')
                    ->orWhere('users_id', $checkoutUser->id);
            })
            ->orderByDesc('minimum_amount')
            ->get();

        foreach ($candidates as $candidate) {
            if (!empty($candidate->max_overall_usage) && $candidate->max_overall_usage > 0) {
                if ($candidate->couponUsageHistories()->count() >= $candidate->max_overall_usage) {
                    continue;
                }
            }

            if ($candidate->noofuse > 0) {
                $usedCount = $candidate->couponUsageHistories()
                    ->where('user_type_id', $checkoutUser->id)
                    ->where('user_type_type', get_class($checkoutUser))
                    ->count();

                if ($usedCount >= $candidate->noofuse) {
                    continue;
                }
            }

            return $candidate;
        }

        return null;
    }

    private function formatCouponSuggestion(Coupon $coupon): string
    {
        $label = trim((string) $coupon->name) !== ''
            ? "{$coupon->code} - {$coupon->name}"
            : $coupon->code;

        return "{$label} (" . money($coupon->minimum_amount) . '+)';
    }

    /**
     * Local system departments that belong to the current app.
     *
     * @return string[]
     */
    private function localSystemDepartments(): array
    {
        return ApplicationEnvironment::$stock_model_string == 'supermarkets_stock_prices'
            ? ['retail']
            : ['wholesales', 'bulksales'];
    }

    /**
     * Fallback when the local system cannot be reached: the customer's completed
     * online orders in mystore (does not include in-store purchases).
     */
    private function localOrdersTotal($checkoutUser, Carbon $fromDate, Carbon $toDate): float
    {
        return (float) Order::query()
            ->where('customer_type', get_class($checkoutUser))
            ->where('customer_id', $checkoutUser->id)
            ->where('app_id', ApplicationEnvironment::$id)
            ->whereIn('status_id', [status('Dispatched'), status('Complete')])
            ->whereRaw('COALESCE(order_date, created_at) BETWEEN ? AND ?', [$fromDate, $toDate])
            ->sum('total');
    }

}

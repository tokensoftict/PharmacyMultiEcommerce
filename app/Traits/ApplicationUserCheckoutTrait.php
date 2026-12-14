<?php
namespace App\Traits;

use App\Classes\ApplicationEnvironment;
use App\Http\Resources\Api\Stock\StockInCartResource;
use App\Http\Resources\Api\Stock\StockInWishlistResource;
use App\Models\DeliveryMethod;
use App\Models\OrderTotal;
use App\Models\PaymentMethod;
use App\Models\Stock;
use App\Repositories\DsdRepository;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

trait ApplicationUserCheckoutTrait
{
    /**
     * The customer's id in the local system (PSGDC `customers.id`).
     *
     * `local_customer_id` is mystore's own `local_customers.id`; the PSGDC id is
     * stored on that record as `local_id`.
     */
    public function localSystemCustomerId(): ?int
    {
        $localId = $this->localCustomer->local_id ?? null;

        if (empty($localId)) {
            $localId = $this->customer_local_id ?? null;
        }

        return empty($localId) ? null : (int) $localId;
    }

    /**
     * Phone number used to find the customer in the local system when the id is unknown.
     */
    public function localSystemPhoneNumber(): ?string
    {
        $phone = $this->phone ?? ($this->user->phone ?? null);
        $phone = trim((string) $phone);

        return $phone === '' ? null : $phone;
    }

    /**
     * Validate the cart. Tries the local Cloudflare tunnel service first; if it is
     * unavailable (or returns an unusable response) falls back to the local check.
     *
     * @return array
     */
    public final function validateInventory(): array
    {
        $cart = $this->cart ?? [];
        if (count($cart) == 0) return ['status' => true];

        $tunnelResult = $this->validateInventoryViaTunnel($cart);

        if ($tunnelResult !== null) {
            return $tunnelResult;
        }

        return $this->validateInventoryLocally();
    }

    /**
     * Call the tunnel validation endpoint.
     *
     * @param array $cart
     * @return array|null Result in validateInventory format, or null when the tunnel cannot be used.
     */
    protected function validateInventoryViaTunnel(array $cart): ?array
    {
        $config = config('services.invoice_validation', []);
        $url = $config['url'] ?? null;

        if (empty($config['enabled']) || empty($url)) {
            return null;
        }

        // The tunnel (local system) knows stocks by local_stock_id, not mystore's id
        $localIds = Stock::withoutGlobalScopes()
            ->whereIn('id', array_keys($cart))
            ->pluck('local_stock_id', 'id')
            ->toArray();

        $items = [];
        $localToCartId = [];
        foreach ($cart as $stockId => $item) {
            $localId = $localIds[$stockId] ?? null;
            if (empty($localId)) {
                // Cannot map this product to the local system => use local validation
                return null;
            }
            $localToCartId[(int) $localId] = $stockId;
            $items[] = [
                'stock_id' => (int) $localId,
                'quantity' => (int) ($item['quantity'] ?? 0),
            ];
        }

        $payload = [
            'department' => ApplicationEnvironment::$stock_model_string == 'supermarkets_stock_prices' ? 'retail' : 'wholesales',
            'customer_id' => $this->localSystemCustomerId(),
            'check_purchase_limit' => true,
            'items' => $items,
        ];

        try {
            $request = Http::acceptJson()
                ->asJson()
                ->connectTimeout($config['connect_timeout'] ?? 3)
                ->timeout($config['timeout'] ?? 8);

            if (!empty($config['api_key'])) {
                $request = $request->withHeaders(['X-API-KEY' => $config['api_key']]);
            }

            $response = $request->post($url, $payload);
        } catch (\Throwable $e) {
            Log::warning('Invoice validation tunnel unavailable, using local validation: ' . $e->getMessage());
            return null;
        }

        // Server errors, auth problems, or tunnel errors (e.g. Cloudflare 52x) => fall back
        if ($response->serverError() || in_array($response->status(), [401, 403, 404, 429])) {
            Log::warning('Invoice validation tunnel returned HTTP ' . $response->status() . ', using local validation.');
            return null;
        }

        $body = $response->json();

        // Must be a proper validation result: boolean `valid` and, for failures, a `data` block
        if (!is_array($body) || !array_key_exists('valid', $body) || !is_bool($body['valid'])) {
            Log::warning('Invoice validation tunnel returned an unexpected response, using local validation.');
            return null;
        }

        if ($body['valid'] === true) {
            return ['status' => true];
        }

        // Structural/payload errors (no `data`) are not stock verdicts => fall back
        if (!isset($body['data']) || !is_array($body['data']) || empty($body['errors']) || !is_array($body['errors'])) {
            Log::warning('Invoice validation tunnel rejected the payload, using local validation.');
            return null;
        }

        $tunnelItems = collect($body['data']['items'] ?? [])->keyBy('stock_id');
        $errors = [];

        foreach ($body['errors'] as $localStockId => $message) {
            $tunnelItem = $tunnelItems->get((int) $localStockId, []);
            $cartId = $localToCartId[(int) $localStockId] ?? null;
            if ($cartId === null) {
                continue;
            }
            $errors[] = [
                'id' => (int) $cartId,
                'name' => $tunnelItem['name'] ?? null,
                'available' => $tunnelItem['available_qty'] ?? null,
                'requested' => $cart[$cartId]['quantity'] ?? ($tunnelItem['quantity'] ?? null),
                'message' => is_array($message) ? implode(' ', $message) : $message,
            ];
        }

        // Errors we cannot attribute to a cart item => don't trust the verdict, fall back
        if (count($errors) === 0) {
            return null;
        }

        return [
            'status' => false,
            'errors' => $errors,
            'message' => "Some items in your cart are out of stock or have insufficient inventory."
        ];
    }

    /**
     * Original local inventory validation (fallback when the tunnel is unavailable).
     *
     * @return array
     */
    public final function validateInventoryLocally(): array
    {
        $cart = $this->cart ?? [];
        if (count($cart) == 0) return ['status' => true];

        $stockIDs = array_keys($cart);
        $stocks = Stock::whereIn('id', $stockIDs)->get();

        $errors = [];
        foreach ($stocks as $stock) {
            $requestedQty = $cart[$stock->id]['quantity'];
            if ($stock->{ApplicationEnvironment::$stock_model_string}?->quantity < $requestedQty) {
                $errors[] = [
                    'id' => $stock->id,
                    'name' => $stock->name,
                    'available' => $stock->quantity,
                    'requested' => $requestedQty,
                    'message' => "Insufficient inventory for {$stock->name}. Only {$stock->{ApplicationEnvironment::$stock_model_string}?->quantity} available."
                ];
            }
        }

        if (count($errors) > 0) {
            return [
                'status' => false,
                'errors' => $errors,
                'message' => "Some items in your cart are out of stock or have insufficient inventory."
            ];
        }

        return ['status' => true];
    }


    /**
     * @return int
     */
    public final function calculateShoppingCartTotal(): int
    {
        if (is_null($this->cart))
            return 0;

        $shoppingCart = $this->cart;

        if (count($shoppingCart) == 0) {
            return 0;
        }

        $stockPriceModel = ApplicationEnvironment::$stock_model_string;

        $stockIDs = array_keys($shoppingCart);
        $stocks = Stock::with([$stockPriceModel])->whereIn('id', $stockIDs)->get();
        $department = ApplicationEnvironment::$stock_model_string == "supermarkets_stock_prices" ? 'retail' : 'wholesales';

        return $stocks->sum(function ($stock) use ($shoppingCart, $stockPriceModel, $department) {
            $price = ($stock->special === false ? $stock->{ $stockPriceModel}->price : $stock->special);
            $customPrices = $stock->stockquantityprices->where('department', $department);
            if ($customPrices->count() > 0) {
                $price = $this->resolvePriceByQuantity($shoppingCart[$stock->id]['quantity'], $price, $customPrices->toArray(),$department, $stock);
            }


            // Options Price Adjustment
            $options = $shoppingCart[$stock->id]['options'] ?? [];
            if (count($options) > 0) {
                $price += $this->resolveOptionPrice($stock, $options, $department);
            }

            return $price * $shoppingCart[$stock->id]['quantity'];
        });
    }


    /**
     * @return array
     */
    public final function getWishlistItems(): AnonymousResourceCollection
    {
        $wishlist = $this->wishlist ?? [];
        $stocks = Stock::whereKey(array_keys($wishlist))->get();

        $stocks = $stocks->map(function ($stock) use ($wishlist) {
            $price = ($stock->special === false ? $stock->{ ApplicationEnvironment::$stock_model_string}->price : $stock->special);
            $stock->added_date = $wishlist[$stock->id]['date'];
            $stock->price = $price;
            return $stock;
        });

        return StockInWishlistResource::collection($stocks);
    }

    public final function getCart(): Collection
    {
        $cart = $this->cart ?? [];
        $stocks = Stock::whereKey(array_keys($cart))->get();
        $totalItemsInCarts = 0;
        $department = ApplicationEnvironment::$stock_model_string == "supermarkets_stock_prices" ? 'retail' : 'wholesales';

        return $stocks->map(function ($stock) use ($cart, &$totalItemsInCarts, $department) {
            $price = ($stock->special === false ? $stock->{ ApplicationEnvironment::$stock_model_string}->price : $stock->special);
            $customPrices = $stock->stockquantityprices->where('department', $department);
            if ($customPrices->count() > 0) {
                $price = $this->resolvePriceByQuantity($cart[$stock->id]['quantity'], $price, $customPrices->toArray(), $department, $stock);
            }

            // Options Price Adjustment
            $options = $cart[$stock->id]['options'] ?? [];
            if (count($options) > 0) {
                $price += $this->resolveOptionPrice($stock, $options, $department);
            }

            $stock->selected_options = $options;
            $stock->cart_quantity = $cart[$stock->id]['quantity'];
            $stock->added_date = $cart[$stock->id]['date'];
            $stock->price = $price;
            $stock->total = ($cart[$stock->id]['quantity'] * $price);
            $totalItemsInCarts += ($cart[$stock->id]['quantity'] * $price);
            return $stock;
        });
    }

    public final function resolvePriceByQuantity(int $quantity, float $defaultSellingPrice, array $customPrices, string $department, Stock $stock): float
    {
        foreach ($customPrices as $priceRule) {
            $min = (int)$priceRule['min_qty'];
            $max = (int)$priceRule['max_qty'];

            if ($department == "wholesales") {
                if (divide($quantity, $stock->carton) >= $min && divide($quantity,$stock->carton) < $max) {
                    return (float)$priceRule['price'];
                }
            }
            else {

                if ($quantity >= $min && $quantity < $max) {
                    return (float)$priceRule['price'];
                }
            }


        }

        return $defaultSellingPrice;
    }

    public final function resolveOptionPrice($stock, array $selectedOptionIds, string $department): float
    {
        $adjustment = 0;
        $priceField = ($department === 'retail') ? 'retail_price' : 'wholesales_price';
        $prefixField = ($department === 'retail') ? 'retail_price_prefix' : 'wholesales_price_prefix';

        foreach ($stock->stock_option_values as $optionValue) {
            foreach ($optionValue->options as $option) {
                if (in_array($option['id'], $selectedOptionIds)) {
                    $price = (float)($option[$priceField] ?? 0);
                    $prefix = $option[$prefixField] ?? '+';

                    if ($prefix === '+') {
                        $adjustment += $price;
                    }
                    else if ($prefix === '-') {
                        $adjustment -= $price;
                    }
                }
            }
        }

        return $adjustment;
    }

    /**
     * @return array
     */
    public final function getShoppingCartItems(): array
    {
        $cart = $this->cart ?? [];
        $stocks = Stock::whereKey(array_keys($cart))->get();
        $totalItemsInCarts = 0;
        $department = ApplicationEnvironment::$stock_model_string == "supermarkets_stock_prices" ? 'retail' : 'wholesales';

        $stocks = $stocks->map(function ($stock) use ($cart, &$totalItemsInCarts, $department) {
            $price = ($stock->special === false ? $stock->{ ApplicationEnvironment::$stock_model_string}->price : $stock->special);
            $customPrices = $stock->stockquantityprices->where('department', $department);
            if ($customPrices->count() > 0) {
                $price = $this->resolvePriceByQuantity($cart[$stock->id]['quantity'], $price, $customPrices->toArray(), $department, $stock);
            }

            // Options Price Adjustment
            $options = $cart[$stock->id]['options'] ?? [];
            if (count($options) > 0) {
                $price += $this->resolveOptionPrice($stock, $options, $department);
            }

            $stock->selected_options = $options;
            $stock->cart_quantity = $cart[$stock->id]['quantity'];
            $stock->added_date = $cart[$stock->id]['date'];
            $stock->is_dependent = $cart[$stock->id]['is_dependent'] ?? false;
            $stock->parent_stock_id = $cart[$stock->id]['parent_stock_id'] ?? null;
            $stock->price = $price;
            $stock->total = ($cart[$stock->id]['quantity'] * $price);
            $totalItemsInCarts += ($cart[$stock->id]['quantity'] * $price);
            return $stock;
        });


        $meta = [
            "noItems" => $stocks->count(),
            "totalItemsInCarts" => $totalItemsInCarts,
            'totalItemsInCarts_formatted' => money($totalItemsInCarts)
        ];

        $calculateDoorStepDelivery = (new DsdRepository())->calculateDeliveryTotal($cart,
            DeliveryMethod::find(7), []
        );

        if ($calculateDoorStepDelivery['status'] === true) {
            $meta['doorStepDelivery'] = $calculateDoorStepDelivery;
        }

        return [
            "items" => StockInCartResource::collection($stocks),
            "meta" => $meta
        ];
    }


    /**
     * @param int|NULL $shoppingCartSubTotal
     * @return array
     */
    public final function getUserCheckoutSubTotal(int $shoppingCartSubTotal = NULL): array
    {
        $subTotal = $shoppingCartSubTotal ?? $this->calculateShoppingCartTotal();
        $items[] = [
            "name" => "Sub Total",
            "amount" => $subTotal,
            "amount_formatted" => money($subTotal),
            "disabled" => true,
            "autoCheck" => true
        ];

        return [
            'status' => true,
            'items' => $items,
            'total' => $subTotal,
            'total_formatted' => money($subTotal)
        ];
    }
    /**
     * @return array
     */
    public final function getUserCheckOutOrderTotal(int $shoppingCartSubTotal = NULL): array
    {
        $removeOrderTotal = $this->remove_order_total ?? [];
        $subTotal = $shoppingCartSubTotal ?? $this->calculateShoppingCartTotal();
        $orderTotalList = [];

        $totalOfOrderTotal = OrderTotal::where('status', "1")->get();
        $totalOfOrderTotal = $totalOfOrderTotal->sum(function ($orderTotal) use ($subTotal, $removeOrderTotal, &$orderTotalList) {
            if ($orderTotal->order_total_type == "Percentage") {
                $amount = (((float)$orderTotal->value / 100) * $subTotal);
                $orderTotalList[] = [
                    "name" => $orderTotal->title . "[" . $orderTotal->value . "%]",
                    "amount" => $amount,
                    "amount_formatted" => money($amount),
                    "id" => $orderTotal->id,
                    "autoCheck" => !in_array($orderTotal->id, $removeOrderTotal),
                    "disabled" => false
                ];
            }
            else {
                $amount = (int)$orderTotal->value;
                $orderTotalList[] = [
                    "name" => $orderTotal->title . "[" . money($amount) . "]",
                    "amount" => $amount,
                    "amount_formatted" => money($amount),
                    "id" => $orderTotal->id,
                    "autoCheck" => !in_array($orderTotal->id, $removeOrderTotal),
                    "disabled" => false
                ];
            }
            return !in_array($orderTotal->id, $removeOrderTotal) ? $amount : 0;
        });

        // Add Membership Discount if applicable
        $department = \App\Classes\ApplicationEnvironment::$stock_model_string == "supermarkets_stock_prices" ? 'retail' : 'wholesales';

        if ($department === 'retail') {
            $memberGroup = $this->user?->retailMemberGroup;

            if ($memberGroup && $memberGroup->status && $memberGroup->member_discount > 0) {
                $isExpired = false;
                if ($memberGroup->discount_until) {
                    $isExpired = \Carbon\Carbon::parse($memberGroup->discount_until)->isPast();
                }

                if (!$isExpired) {
                    $membershipDiscountValue = ($memberGroup->member_discount / 100) * $subTotal;
                    // Rounding policy: eCommerce usually subtracts, so we make it negative in the total sum if it's a discount
                    // But getUserCheckOutOrderTotal seems to return positive amounts that are later summed.
                    // Looking at Coupon logic in CreateOrderTotalService, it's negative.
                    // However, the sum() above adds $amount.
                    // Let's make it negative to ensure it's a deduction.
                    $amount = -$membershipDiscountValue;

                    $orderTotalList[] = [
                        "name" => "Membership Discount (" . strtoupper($memberGroup->label ?? $memberGroup->name) . ") - " . $memberGroup->member_discount . "%",
                        "amount" => $amount,
                        "amount_formatted" => money($amount),
                        "id" => NULL, // Dynamic entry
                        "code" => "membership_discount",
                        "autoCheck" => true,
                        "disabled" => true
                    ];
                    $totalOfOrderTotal += $amount;
                }
            }
        }

        return [
            'status' => true,
            'items' => $orderTotalList,
            'total' => $totalOfOrderTotal,
            'total_formatted' => money($totalOfOrderTotal)
        ];
    }


    /**
     * @param float|int $total
     * @return array|false[]
     */
    public final function calculatePayStackCharges(float|int $total): array
    {
        $paymentMethod = PaymentMethod::find($this->getCheckoutPaymentMethod());
        $paystackCharges = [];
        if ($paymentMethod and $paymentMethod->code === "Paystack") {
            $paymentMethodRepository = "App\\Repositories\\" . ucwords(strtolower($paymentMethod->code)) . "Repository";
            $paymentMethodRepository = new $paymentMethodRepository();
            $charges = $paymentMethodRepository->calculateCharges($total);

            $paystackCharges[] = [
                "name" => $charges['name'],
                "amount" => $charges['amount'],
                "amount_formatted" => money($charges['amount']),
                "disabled" => false,
                "autoCheck" => true
            ];

            return [
                'status' => true,
                'items' => $paystackCharges,
                'total' => $charges['amount'],
                'total_formatted' => money($charges['amount'])
            ];

        }
        return ['status' => false];
    }


    /**
     * @return array
     */
    public final function getUserCheckDeliveryTotal(): array
    {
        $deliveryMethod = $this->checkout['deliveryMethod']['deliveryMethod'];
        if (!$deliveryMethod) {
            return [
                'status' => false,
                'message' => "Unable able to determine your delivery Method"
            ];
        }


        $shoppingCart = $this->cart;
        $deliveryItems = [];

        //calculate the delivery Cost
        $methodOfDelivery = DeliveryMethod::findorfail($deliveryMethod);
        //call the associated delivery repository to calculate delivery cost
        $code = $methodOfDelivery->code;
        $deliveryRepository = "App\\Repositories\\" . ucwords(strtolower($code)) . "Repository";
        $deliveryRepository = new $deliveryRepository();
        $deliveryTotal = $deliveryRepository->calculateDeliveryTotal($shoppingCart, $methodOfDelivery, $this->checkout['deliveryMethod']['extraData']);

        if ($deliveryTotal['status'] === false)
            return [
                'status' => false,
                'message' => $deliveryTotal['error']
            ];

        $deliveryItems[] = [
            "name" => $deliveryTotal['name'] . " - " . money($deliveryTotal['amount']),
            "amount" => $deliveryTotal['amount'],
            "original_amount_formatted" => $deliveryTotal['original_amount_formatted'] ?? money($deliveryTotal['amount']),
            "is_free" => $deliveryTotal['is_free'] ?? false,
            "amount_formatted" => money($deliveryTotal['amount']),
            "disabled" => true,
            "autoCheck" => true
        ];

        return [
            'status' => true,
            'items' => $deliveryItems,
            'total' => $deliveryTotal['amount'],
            'total_formatted' => money($deliveryTotal['amount'])
        ];
    }
}
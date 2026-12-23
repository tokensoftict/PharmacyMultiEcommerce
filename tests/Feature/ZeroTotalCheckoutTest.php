<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Checkout\ConfirmPaymentController;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Models\WholesalesUser;
use App\Repositories\PaystackRepository;
use App\Services\Api\Checkout\ConfirmOrderService;
use App\Services\Order\CreateOrderProductService;
use App\Services\Order\CreateOrderService;
use App\Services\Order\CreateOrderTotalService;
use App\Classes\ApplicationEnvironment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class ZeroTotalCheckoutTest extends TestCase
{
    public function test_paystack_charges_are_zero_when_total_is_zero_or_negative(): void
    {
        $repo = new PaystackRepository();

        $this->assertSame(0, $repo->calculateCharges(0)['amount']);
        $this->assertSame(0, $repo->calculateCharges(-168)['amount']);
    }

    public function test_paystack_confirm_payment_handles_missing_reference_gracefully(): void
    {
        $repo = new PaystackRepository();
        $method = new PaymentMethod();

        $result = $repo->confirmPayment($method, []);

        $this->assertFalse($result['status']);
        $this->assertSame('Payment reference is required.', $result['message']);
    }

    public function test_confirm_order_clamps_negative_total_to_zero_and_caps_coupon(): void
    {
        $fakeCheckoutUser = new class {
            public array $cart = [1 => ['quantity' => 1]];
            public array $coupon_data = [
                'id' => 10,
                'name' => 'CHRISTMAS PROMO[GDCXMAS] 10,000.00',
                'amount' => -2400.0,
                'amount_formatted' => '-2,400.00',
            ];

            public function validateInventory(): array
            {
                return ['status' => true];
            }

            public function calculateShoppingCartTotal(): int
            {
                return 2400;
            }

            public function getUserCheckoutSubTotal(int $subTotal): array
            {
                return [
                    'status' => true,
                    'items' => [['name' => 'Sub Total', 'amount' => 2400, 'amount_formatted' => '2,400.00']],
                    'total' => 2400,
                ];
            }

            public function getUserCheckDeliveryTotal(): array
            {
                return [
                    'status' => true,
                    'items' => [['name' => 'Pick-up At Store - 0.00', 'amount' => 0, 'amount_formatted' => '0.00']],
                    'total' => 0,
                ];
            }

            public function getUserCheckOutOrderTotal(int $subTotal): array
            {
                return [
                    'status' => true,
                    'items' => [['name' => 'Membership Discount - 7%', 'amount' => -168, 'amount_formatted' => '-168.00']],
                    'total' => -168,
                ];
            }

            public function getCheckoutPaymentMethod(): int
            {
                return 2; // Paystack
            }

            public function calculatePayStackCharges(float|int $total): array
            {
                throw new \RuntimeException('Paystack charges should not be calculated when total is 0');
            }
        };

        $service = new ConfirmOrderService();
        $service->checkoutUser = $fakeCheckoutUser;

        $result = $service->confirmOrderReturnAnalysis();

        $this->assertTrue($result['status']);
        $this->assertSame(0.0, $result['confirmOrder']['totalToPay']);
        $this->assertSame('0.00', $result['confirmOrder']['totalToPayFormatted']);

        $couponLine = collect($result['confirmOrder']['paymentAnalysis'])->firstWhere('hasCoupon', true);
        $this->assertSame(-2232.0, $couponLine['amount']);
        $this->assertSame('-2,232.00', $couponLine['amount_formatted']);
    }

    public function test_confirm_payment_skips_payment_gateway_when_total_is_zero(): void
    {
        \Illuminate\Support\Facades\Schema::dropIfExists('wholesales_users');
        \Illuminate\Support\Facades\Schema::create('wholesales_users', function (\Illuminate\Database\Schema\Blueprint $table) {
            $table->id();
            $table->text('cart')->nullable();
            $table->text('checkout')->nullable();
            $table->text('coupon_data')->nullable();
            $table->text('remove_order_total')->nullable();
            $table->timestamps();
        });

        ApplicationEnvironment::$appRelated = 'wholesales_user';

        $realCheckoutUser = new WholesalesUser();
        $realCheckoutUser->id = 1;
        $realCheckoutUser->checkout = [
            'deliveryMethod' => ['deliveryMethod' => 1],
            'paymentMethod' => 999,
        ];
        $realCheckoutUser->save();

        $fakeTotalUser = new class {
            public array $cart = [1 => ['quantity' => 1]];
            public array $coupon_data = ['id' => 10, 'name' => 'PROMO', 'amount' => -2400.0, 'amount_formatted' => '-2,400.00'];
            public function validateInventory(): array { return ['status' => true]; }
            public function calculateShoppingCartTotal(): int { return 2400; }
            public function getUserCheckoutSubTotal(int $s): array { return ['status' => true, 'items' => [['name' => 'Sub Total', 'amount' => 2400]], 'total' => 2400]; }
            public function getUserCheckDeliveryTotal(): array { return ['status' => true, 'items' => [['name' => 'Pickup', 'amount' => 0]], 'total' => 0]; }
            public function getUserCheckOutOrderTotal(int $s): array { return ['status' => true, 'items' => [['name' => 'Membership', 'amount' => -168]], 'total' => -168]; }
            public function getCheckoutPaymentMethod(): int { return 999; }
        };

        $authUser = new class extends User {
            public $wsUser;

            public function wholesales_user()
            {
                return new class($this->wsUser) {
                    public function __construct(private $model)
                    {
                    }

                    public function first()
                    {
                        return $this->model;
                    }
                };
            }
        };
        $authUser->wsUser = $realCheckoutUser;
        $authUser->id = 1;

        $request = Request::create('/api/v1/checkout/confirm_payment', 'POST', []);
        $this->app->instance('request', $request);
        Auth::setUser($authUser);

        $confirmOrderService = new ConfirmOrderService();
        $confirmOrderService->checkoutUser = $fakeTotalUser;

        $controller = new ConfirmPaymentController(
            $confirmOrderService,
            new CreateOrderService(),
            new CreateOrderTotalService(),
            new CreateOrderProductService()
        );

        // Payment method 999 does not exist (and payment_methods table does not exist),
        // so if the gateway check were NOT skipped, it would fail BEFORE entering DB::transaction.
        $reachedTransaction = false;
        DB::shouldReceive('transaction')->once()->andReturnUsing(function () use (&$reachedTransaction) {
            $reachedTransaction = true;
            return response()->json(['status' => true, 'data' => ['total' => 0]], 200);
        });

        $response = $controller($request);

        $this->assertTrue($reachedTransaction);
        $this->assertSame(200, $response->getStatusCode());
    }
}

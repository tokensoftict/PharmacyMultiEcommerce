<?php

namespace Tests\Feature;

use App\Classes\ApplicationEnvironment;
use App\Http\Controllers\Api\Checkout\ApplyCouponCodeController;
use App\Models\Coupon;
use App\Models\User;
use App\Models\WholesalesUser;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CouponMaxOverallUsageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'array']);
        Cache::flush();

        Schema::dropIfExists('customer_types');
        Schema::dropIfExists('customer_groups');
        Schema::dropIfExists('wholesales_users');
        Schema::dropIfExists('coupon_stocks');
        Schema::dropIfExists('coupon_usage_histories');
        Schema::dropIfExists('coupons');
        Schema::dropIfExists('voucher_codes');
        Schema::dropIfExists('statuses');

        Schema::create('statuses', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        DB::table('statuses')->insert([
            ['id' => 1, 'name' => 'Pending'],
            ['id' => 2, 'name' => 'Approved'],
        ]);

        Schema::create('voucher_codes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('app_id')->nullable();
            $table->string('code')->nullable();
            $table->timestamps();
        });

        Schema::create('coupons', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('code');
            $table->string('coupon_type')->default('General');
            $table->date('valid_from');
            $table->date('valid_to');
            $table->date('order_valid_from')->nullable();
            $table->date('order_valid_to')->nullable();
            $table->integer('noofuse')->default(0);
            $table->unsignedInteger('max_overall_usage')->nullable();
            $table->string('type')->default('Fixed');
            $table->decimal('type_value', 15, 2)->default(0);
            $table->decimal('minimum_amount', 15, 2)->default(0);
            $table->unsignedBigInteger('app_id')->nullable();
            $table->string('users_type')->nullable();
            $table->unsignedBigInteger('users_id')->nullable();
            $table->unsignedBigInteger('customer_type_id')->nullable();
            $table->unsignedBigInteger('customer_group_id')->nullable();
            $table->unsignedBigInteger('status_id')->default(2);
            $table->timestamps();
        });

        Schema::create('coupon_usage_histories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('coupon_id');
            $table->unsignedBigInteger('user_type_id');
            $table->string('user_type_type');
            $table->timestamps();
        });

        Schema::create('customer_groups', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
        });

        Schema::create('customer_types', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
        });

        Schema::create('wholesales_users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('customer_group_id')->nullable();
            $table->unsignedBigInteger('customer_type_id')->nullable();
            $table->text('cart')->nullable();
            $table->text('coupon_data')->nullable();
            $table->timestamps();
        });

        Schema::create('coupon_stocks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('coupon_id');
            $table->unsignedBigInteger('local_stock_id');
            $table->timestamps();
        });

        ApplicationEnvironment::$id = 5;
        ApplicationEnvironment::$appRelated = 'wholesales_user';
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Schema::dropIfExists('customer_types');
        Schema::dropIfExists('customer_groups');
        Schema::dropIfExists('wholesales_users');
        Schema::dropIfExists('coupon_stocks');
        Schema::dropIfExists('coupon_usage_histories');
        Schema::dropIfExists('coupons');
        Schema::dropIfExists('voucher_codes');
        Schema::dropIfExists('statuses');
        parent::tearDown();
    }

    private function bindCheckoutUser(int $id = 10): WholesalesUser
    {
        $checkoutUser = new WholesalesUser();
        $checkoutUser->id = $id;
        $checkoutUser->customer_group_id = 1;
        $checkoutUser->customer_type_id = 1;
        $checkoutUser->save();

        $authUser = new class extends User {
            public ?WholesalesUser $wsUser = null;

            public function wholesales_user()
            {
                return new class($this->wsUser) {
                    public function __construct(private ?WholesalesUser $model)
                    {
                    }

                    public function first()
                    {
                        return $this->model;
                    }
                };
            }
        };
        $authUser->wsUser = $checkoutUser;
        $authUser->id = 1;

        $request = Request::create('/api/v1/checkout/apply_coupon', 'POST', ['code' => 'CAP2']);
        $this->app->instance('request', $request);
        \Illuminate\Support\Facades\Auth::setUser($authUser);

        return $checkoutUser;
    }

    public function test_rejects_coupon_when_max_overall_usage_is_reached(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-21 10:00:00'));

        $coupon = Coupon::create([
            'name' => 'Capped Promo',
            'code' => 'CAP2',
            'coupon_type' => 'General',
            'valid_from' => '2026-12-01',
            'valid_to' => '2026-12-31',
            'noofuse' => 5,
            'max_overall_usage' => 2,
            'type' => 'Fixed',
            'type_value' => 1000,
            'minimum_amount' => 0,
            'app_id' => 5,
            'status_id' => 2,
        ]);

        // Two different customers already used this coupon (individual usage for user 10 is 0)
        DB::table('coupon_usage_histories')->insert([
            ['coupon_id' => $coupon->id, 'user_type_id' => 99, 'user_type_type' => WholesalesUser::class],
            ['coupon_id' => $coupon->id, 'user_type_id' => 100, 'user_type_type' => WholesalesUser::class],
        ]);

        $this->bindCheckoutUser(10);

        $response = (new ApplyCouponCodeController())(request());
        $payload = $response->getData(true);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('maximum overall usage limit', $payload['error']);
    }

    public function test_allows_coupon_when_under_max_overall_usage(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-21 10:00:00'));

        $coupon = Coupon::create([
            'name' => 'Capped Promo',
            'code' => 'CAP2',
            'coupon_type' => 'General',
            'valid_from' => '2026-12-01',
            'valid_to' => '2026-12-31',
            'noofuse' => 5,
            'max_overall_usage' => 2,
            'type' => 'Fixed',
            'type_value' => 1000,
            'minimum_amount' => 0,
            'app_id' => 5,
            'status_id' => 2,
        ]);

        // Only 1 overall usage so far
        DB::table('coupon_usage_histories')->insert([
            ['coupon_id' => $coupon->id, 'user_type_id' => 99, 'user_type_type' => WholesalesUser::class],
        ]);

        $checkoutUser = $this->bindCheckoutUser(10);

        $response = (new ApplyCouponCodeController())(request());

        $this->assertSame(200, $response->getStatusCode(), json_encode($response->getData(true)));
        $this->assertNotEmpty($checkoutUser->fresh()->coupon_data);
    }

    public function test_confirm_order_rejects_already_applied_coupon_when_max_overall_usage_is_reached(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-23 13:00:00'));

        $coupon = Coupon::create([
            'name' => 'Capped Promo',
            'code' => 'CAP2',
            'coupon_type' => 'OrderBased',
            'valid_from' => '2026-12-01',
            'valid_to' => '2026-12-31',
            'noofuse' => 5,
            'max_overall_usage' => 2,
            'type' => 'Fixed',
            'type_value' => 1000,
            'minimum_amount' => 0,
            'app_id' => 5,
            'status_id' => 2,
        ]);

        // Two other customers reached the cap AFTER this customer had already applied the coupon
        DB::table('coupon_usage_histories')->insert([
            ['coupon_id' => $coupon->id, 'user_type_id' => 99, 'user_type_type' => WholesalesUser::class],
            ['coupon_id' => $coupon->id, 'user_type_id' => 100, 'user_type_type' => WholesalesUser::class],
        ]);

        $fakeCheckoutUser = new class($coupon->id) {
            public int $id = 10;
            public array $cart = [1 => ['quantity' => 1]];
            public array $coupon_data;

            public function __construct(int $couponId)
            {
                $this->coupon_data = [
                    'id' => $couponId,
                    'discount_id' => $couponId,
                    'discount_type' => 'Coupon',
                    'name' => 'Capped Promo[CAP2] 1,000.00',
                    'amount' => -1000.0,
                ];
            }

            public function validateInventory(): array { return ['status' => true]; }
            public function calculateShoppingCartTotal(): int { return 5000; }
            public function getUserCheckoutSubTotal(int $s): array { return ['status' => true, 'items' => [['name' => 'Sub Total', 'amount' => 5000]], 'total' => 5000]; }
            public function getUserCheckDeliveryTotal(): array { return ['status' => true, 'items' => [['name' => 'Pickup', 'amount' => 0]], 'total' => 0]; }
            public function getUserCheckOutOrderTotal(int $s): array { return ['status' => true, 'items' => [], 'total' => 0]; }
            public function getCheckoutPaymentMethod(): int { return 1; }
        };

        $service = new \App\Services\Api\Checkout\ConfirmOrderService();
        $service->checkoutUser = $fakeCheckoutUser;

        $result = $service->confirmOrderReturnAnalysis();

        $this->assertFalse($result['status']);
        $this->assertStringContainsString('maximum overall usage limit', $result['message']);
    }
}

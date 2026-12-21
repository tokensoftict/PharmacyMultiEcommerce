<?php

namespace Tests\Feature;

use App\Classes\ApplicationEnvironment;
use App\Http\Controllers\Api\Checkout\ApplyCouponCodeController;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\TestCase;

class OrderBasedCouponValidationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cache.default' => 'array',
            'services.invoice_validation' => [
                'enabled' => true,
                'purchase_summary_url' => 'https://validation.generaldrugcentre.com/api/v1/customer/purchase-summary',
                'api_key' => 'test-key',
                'timeout' => 5,
                'connect_timeout' => 2,
            ],
        ]);
        Cache::flush();

        Schema::dropIfExists('coupon_usage_histories');
        Schema::dropIfExists('coupons');
        Schema::dropIfExists('orders');
        Schema::dropIfExists('statuses');

        Schema::create('statuses', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        DB::table('statuses')->insert([
            ['id' => 1, 'name' => 'Pending'],
            ['id' => 2, 'name' => 'Dispatched'],
            ['id' => 3, 'name' => 'Complete'],
        ]);

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('customer_type');
            $table->unsignedBigInteger('customer_id');
            $table->unsignedBigInteger('app_id');
            $table->unsignedBigInteger('status_id');
            $table->date('order_date')->nullable();
            $table->decimal('total', 15, 2)->default(0);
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
            $table->unsignedBigInteger('users_id')->nullable();
            $table->unsignedBigInteger('customer_type_id')->nullable();
            $table->unsignedBigInteger('customer_group_id')->nullable();
            $table->unsignedBigInteger('status_id')->default(3);
            $table->timestamps();
        });

        Schema::create('coupon_usage_histories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('coupon_id');
            $table->unsignedBigInteger('user_type_id');
            $table->string('user_type_type');
            $table->timestamps();
        });

        ApplicationEnvironment::$id = 5;
        ApplicationEnvironment::$stock_model_string = 'wholesales_stock_prices';
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Schema::dropIfExists('coupon_usage_histories');
        Schema::dropIfExists('coupons');
        Schema::dropIfExists('orders');
        Schema::dropIfExists('statuses');
        parent::tearDown();
    }

    private function invokeValidation(object $discount, string $discountType, object $checkoutUser): ?string
    {
        $controller = new ApplyCouponCodeController();
        $method = new ReflectionMethod($controller, 'validateOrderBasedEligibility');
        $method->setAccessible(true);

        return $method->invoke($controller, $discount, $discountType, $checkoutUser);
    }

    private function fakeUser(int $id = 10, ?int $localId = 456, ?string $phone = '08031234567'): object
    {
        return new class($id, $localId, $phone) {
            public int $id;

            public function __construct(int $id, private ?int $localId, private ?string $phone)
            {
                $this->id = $id;
            }

            public function localSystemCustomerId(): ?int
            {
                return $this->localId;
            }

            public function localSystemPhoneNumber(): ?string
            {
                return $this->phone;
            }
        };
    }

    public function test_returns_configuration_error_when_dates_missing_or_inverted(): void
    {
        $user = $this->fakeUser();

        $missing = (object) [
            'order_valid_from' => null,
            'order_valid_to' => '2026-11-30',
            'minimum_amount' => 10000,
        ];
        $this->assertSame(
            'This coupon is not configured correctly. Please contact support.',
            $this->invokeValidation($missing, 'Coupon', $user)
        );

        $inverted = (object) [
            'order_valid_from' => '2026-12-01',
            'order_valid_to' => '2026-11-01',
            'minimum_amount' => 10000,
        ];
        $this->assertSame(
            'This voucher is not configured correctly. Please contact support.',
            $this->invokeValidation($inverted, 'Voucher', $user)
        );
    }

    public function test_skips_check_when_minimum_amount_is_zero(): void
    {
        Http::fake();

        $discount = (object) [
            'order_valid_from' => '2026-11-01',
            'order_valid_to' => '2026-11-30',
            'minimum_amount' => 0,
        ];

        $this->assertNull($this->invokeValidation($discount, 'Coupon', $this->fakeUser()));
        Http::assertNothingSent();
    }

    public function test_passes_when_tunnel_total_meets_minimum_even_without_local_orders(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-20 12:00:00'));

        Http::fake([
            '*' => Http::response([
                'status' => true,
                'found' => true,
                'data' => ['total' => 50000],
            ], 200),
        ]);

        $discount = (object) [
            'id' => 1,
            'order_valid_from' => '2026-11-01',
            'order_valid_to' => '2026-11-30',
            'minimum_amount' => 50000,
        ];

        $this->assertNull($this->invokeValidation($discount, 'Coupon', $this->fakeUser()));
    }

    public function test_rejects_when_tunnel_total_below_minimum_with_past_and_current_wording(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00'));

        Http::fake([
            '*' => Http::response([
                'status' => true,
                'found' => true,
                'data' => ['total' => 25000],
            ], 200),
        ]);

        $discount = (object) [
            'id' => 1,
            'order_valid_from' => '2026-11-01',
            'order_valid_to' => '2026-11-30',
            'minimum_amount' => 50000,
        ];

        $error = $this->invokeValidation($discount, 'Coupon', $this->fakeUser());

        $this->assertStringContainsString('in that period was 25,000.00', $error);
        $this->assertStringContainsString('at least 50,000.00', $error);
    }

    public function test_falls_back_to_local_orders_when_tunnel_unavailable(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-20 12:00:00'));

        Http::fake([
            '*' => Http::response(['message' => 'Tunnel down'], 502),
        ]);

        $user = $this->fakeUser(10);

        DB::table('orders')->insert([
            [
                'customer_type' => get_class($user),
                'customer_id' => 10,
                'app_id' => 5,
                'status_id' => 3, // Complete
                'order_date' => '2026-11-10',
                'total' => 60000,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'customer_type' => get_class($user),
                'customer_id' => 10,
                'app_id' => 5,
                'status_id' => 1, // Pending (ignored)
                'order_date' => '2026-11-12',
                'total' => 99999,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $discount = (object) [
            'id' => 1,
            'order_valid_from' => '2026-11-01',
            'order_valid_to' => '2026-11-30',
            'minimum_amount' => 50000,
        ];

        $this->assertNull($this->invokeValidation($discount, 'Coupon', $user));
    }

    public function test_rejects_lower_tier_coupon_and_points_to_higher_eligible_coupon(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-20 12:00:00'));

        Http::fake([
            '*' => Http::response([
                'status' => true,
                'found' => true,
                'data' => ['total' => 600000],
            ], 200),
        ]);

        DB::table('coupons')->insert([
            [
                'id' => 1,
                'name' => 'Tier 2',
                'code' => 'TIER200',
                'coupon_type' => 'OrderBased',
                'valid_from' => '2026-11-01',
                'valid_to' => '2026-11-30',
                'order_valid_from' => '2026-11-01',
                'order_valid_to' => '2026-11-30',
                'minimum_amount' => 200000,
                'app_id' => 5,
                'status_id' => 3,
            ],
            [
                'id' => 2,
                'name' => 'VIP Tier',
                'code' => 'VIP500',
                'coupon_type' => 'OrderBased',
                'valid_from' => '2026-11-01',
                'valid_to' => '2026-11-30',
                'order_valid_from' => '2026-11-01',
                'order_valid_to' => '2026-11-30',
                'minimum_amount' => 500000,
                'app_id' => 5,
                'status_id' => 3,
            ],
        ]);

        $tier2 = DB::table('coupons')->where('id', 1)->first();
        $vip = DB::table('coupons')->where('id', 2)->first();

        $error = $this->invokeValidation($tier2, 'Coupon', $this->fakeUser());

        $this->assertNotNull($error);
        $this->assertStringContainsString('exceeds the tier for this coupon', $error);
        $this->assertStringContainsString('VIP500 - VIP Tier (500,000.00+)', $error);

        // Applying the highest matching tier succeeds
        $this->assertNull($this->invokeValidation($vip, 'Coupon', $this->fakeUser()));
    }

    public function test_suggests_lower_eligible_coupon_when_spend_is_below_minimum(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-20 12:00:00'));

        Http::fake([
            '*' => Http::response([
                'status' => true,
                'found' => true,
                'data' => ['total' => 250000],
            ], 200),
        ]);

        DB::table('coupons')->insert([
            [
                'id' => 1,
                'name' => 'Tier 2',
                'code' => 'TIER200',
                'coupon_type' => 'OrderBased',
                'valid_from' => '2026-11-01',
                'valid_to' => '2026-11-30',
                'order_valid_from' => '2026-11-01',
                'order_valid_to' => '2026-11-30',
                'minimum_amount' => 200000,
                'app_id' => 5,
                'status_id' => 3,
            ],
            [
                'id' => 2,
                'name' => 'VIP Tier',
                'code' => 'VIP500',
                'coupon_type' => 'OrderBased',
                'valid_from' => '2026-11-01',
                'valid_to' => '2026-11-30',
                'order_valid_from' => '2026-11-01',
                'order_valid_to' => '2026-11-30',
                'minimum_amount' => 500000,
                'app_id' => 5,
                'status_id' => 3,
            ],
        ]);

        $vip = DB::table('coupons')->where('id', 2)->first();
        $error = $this->invokeValidation($vip, 'Coupon', $this->fakeUser());

        $this->assertNotNull($error);
        $this->assertStringContainsString('must be at least 500,000.00', $error);
        $this->assertStringContainsString('Please use coupon TIER200 - Tier 2 (200,000.00+) instead.', $error);
    }

    public function test_ignores_ineligible_higher_tier_coupons_and_vouchers(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-20 12:00:00'));

        Http::fake([
            '*' => Http::response([
                'status' => true,
                'found' => true,
                'data' => ['total' => 600000],
            ], 200),
        ]);

        $user = $this->fakeUser(10);

        DB::table('coupons')->insert([
            [
                'id' => 1,
                'name' => 'Tier 2',
                'code' => 'TIER200',
                'coupon_type' => 'OrderBased',
                'valid_from' => '2026-11-01',
                'valid_to' => '2026-11-30',
                'order_valid_from' => '2026-11-01',
                'order_valid_to' => '2026-11-30',
                'minimum_amount' => 200000,
                'app_id' => 5,
                'status_id' => 3,
                'noofuse' => 0,
            ],
            [
                'id' => 2,
                'name' => 'Exhausted VIP',
                'code' => 'VIP500',
                'coupon_type' => 'OrderBased',
                'valid_from' => '2026-11-01',
                'valid_to' => '2026-11-30',
                'order_valid_from' => '2026-11-01',
                'order_valid_to' => '2026-11-30',
                'minimum_amount' => 500000,
                'app_id' => 5,
                'status_id' => 3,
                'noofuse' => 1,
            ],
            [
                'id' => 3,
                'name' => 'Pending VIP',
                'code' => 'PENDING500',
                'coupon_type' => 'OrderBased',
                'valid_from' => '2026-11-01',
                'valid_to' => '2026-11-30',
                'order_valid_from' => '2026-11-01',
                'order_valid_to' => '2026-11-30',
                'minimum_amount' => 500000,
                'app_id' => 5,
                'status_id' => 1, // Pending
                'noofuse' => 0,
            ],
        ]);

        // User already used VIP500 once
        DB::table('coupon_usage_histories')->insert([
            'coupon_id' => 2,
            'user_type_id' => 10,
            'user_type_type' => get_class($user),
        ]);

        $tier2 = DB::table('coupons')->where('id', 1)->first();

        // Since VIP500 is exhausted and PENDING500 is pending, TIER200 remains eligible
        $this->assertNull($this->invokeValidation($tier2, 'Coupon', $user));

        // Vouchers never trigger coupon auto-tiering
        DB::table('coupons')->where('id', 3)->update(['status_id' => 3]);
        $this->assertNull($this->invokeValidation($tier2, 'Voucher', $user));
    }

    public function test_skips_candidate_coupon_that_reached_max_overall_usage(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-20 12:00:00'));

        Http::fake([
            '*' => Http::response([
                'status' => true,
                'found' => true,
                'data' => ['total' => 600000],
            ], 200),
        ]);

        $user = $this->fakeUser(10);

        DB::table('coupons')->insert([
            [
                'id' => 1,
                'name' => 'Tier 2',
                'code' => 'TIER200',
                'coupon_type' => 'OrderBased',
                'valid_from' => '2026-11-01',
                'valid_to' => '2026-11-30',
                'order_valid_from' => '2026-11-01',
                'order_valid_to' => '2026-11-30',
                'minimum_amount' => 200000,
                'app_id' => 5,
                'status_id' => 3,
                'noofuse' => 0,
                'max_overall_usage' => null,
            ],
            [
                'id' => 2,
                'name' => 'Capped VIP',
                'code' => 'VIP500',
                'coupon_type' => 'OrderBased',
                'valid_from' => '2026-11-01',
                'valid_to' => '2026-11-30',
                'order_valid_from' => '2026-11-01',
                'order_valid_to' => '2026-11-30',
                'minimum_amount' => 500000,
                'app_id' => 5,
                'status_id' => 3,
                'noofuse' => 5,
                'max_overall_usage' => 2,
            ],
        ]);

        // Two different customers already used VIP500
        DB::table('coupon_usage_histories')->insert([
            ['coupon_id' => 2, 'user_type_id' => 99, 'user_type_type' => get_class($user)],
            ['coupon_id' => 2, 'user_type_id' => 100, 'user_type_type' => get_class($user)],
        ]);

        $tier2 = DB::table('coupons')->where('id', 1)->first();

        // VIP500 reached its overall cap (2), so TIER200 remains eligible
        $this->assertNull($this->invokeValidation($tier2, 'Coupon', $user));
    }
}

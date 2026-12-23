<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class RestoreMissingOrderCouponsCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'array']);
        Cache::flush();

        Schema::dropIfExists('coupon_usage_histories');
        Schema::dropIfExists('order_total_orders');
        Schema::dropIfExists('order_products');
        Schema::dropIfExists('orders');
        Schema::dropIfExists('coupons');
        Schema::dropIfExists('statuses');

        Schema::create('statuses', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        DB::table('statuses')->insert([
            ['id' => 1, 'name' => 'Submitted'],
            ['id' => 2, 'name' => 'Paid'],
            ['id' => 3, 'name' => 'Dispatched'],
            ['id' => 4, 'name' => 'Complete'],
            ['id' => 5, 'name' => 'Cancelled'],
        ]);

        Schema::create('coupons', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('code');
            $table->string('coupon_type')->default('OrderBased');
            $table->string('type')->default('Fixed');
            $table->decimal('type_value', 15, 2)->default(0);
            $table->decimal('minimum_amount', 15, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_id')->nullable();
            $table->unsignedBigInteger('app_id')->nullable();
            $table->string('customer_type')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->date('order_date')->nullable();
            $table->unsignedBigInteger('status_id')->default(1);
            $table->decimal('total', 15, 2)->default(0);
            $table->json('coupon_information')->nullable();
            $table->json('voucher_information')->nullable();
            $table->timestamps();
        });

        Schema::create('coupon_usage_histories', function (Blueprint $table) {
            $table->id();
            $table->string('code');
            $table->timestamp('use_date')->nullable();
            $table->unsignedBigInteger('coupon_id');
            $table->unsignedBigInteger('app_id')->nullable();
            $table->string('user_type_type');
            $table->unsignedBigInteger('user_type_id');
            $table->timestamps();
        });

        Schema::create('order_products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->integer('quantity')->default(1);
            $table->decimal('price', 15, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('order_total_orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('order_total_id')->nullable();
            $table->string('name');
            $table->decimal('value', 15, 2)->default(0);
            $table->unsignedBigInteger('discount_id')->nullable();
            $table->string('discount_type')->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('coupon_usage_histories');
        Schema::dropIfExists('order_total_orders');
        Schema::dropIfExists('order_products');
        Schema::dropIfExists('orders');
        Schema::dropIfExists('coupons');
        Schema::dropIfExists('statuses');
        parent::tearDown();
    }

    public function test_restores_missing_orderbased_coupons_within_date_range_only(): void
    {
        DB::table('coupons')->insert([
            'id' => 10,
            'name' => 'CHRISTMAS PROMO',
            'code' => 'GDCXMAS',
            'coupon_type' => 'OrderBased',
            'type' => 'Fixed',
            'type_value' => 10000,
            'minimum_amount' => 200000,
        ]);

        $couponInfo = json_encode([
            'name' => 'CHRISTMAS PROMO[GDCXMAS] 10,000.00',
            'discount_id' => 10,
            'discount_type' => 'Coupon',
            'amount' => -10000,
        ]);

        // Order 1: inside range (2026-12-20), missing coupon row, subtotal 8,000 -> capped at -8,000, new total 0
        DB::table('orders')->insert([
            'id' => 1,
            'order_id' => 'ORD-1',
            'order_date' => '2026-12-20',
            'status_id' => 1,
            'total' => 8000,
            'coupon_information' => $couponInfo,
        ]);
        DB::table('order_products')->insert(['order_id' => 1, 'quantity' => 2, 'price' => 4000]);
        DB::table('order_total_orders')->insert(['order_id' => 1, 'name' => 'Sub Total', 'value' => 8000]);

        // Order 2: outside range (2026-12-01), missing coupon row -> should NOT be touched
        DB::table('orders')->insert([
            'id' => 2,
            'order_id' => 'ORD-2',
            'order_date' => '2026-12-01',
            'status_id' => 1,
            'total' => 15000,
            'coupon_information' => $couponInfo,
        ]);
        DB::table('order_products')->insert(['order_id' => 2, 'quantity' => 1, 'price' => 15000]);
        DB::table('order_total_orders')->insert(['order_id' => 2, 'name' => 'Sub Total', 'value' => 15000]);

        // Dry run first makes no changes
        $this->artisan('orders:restore-missing-coupons --from=2026-12-15 --to=2026-12-23 --dry-run')
            ->assertExitCode(0);
        $this->assertSame(8000.0, (float) DB::table('orders')->where('id', 1)->value('total'));

        // Real run restores Order 1 only
        $this->artisan('orders:restore-missing-coupons --from=2026-12-15 --to=2026-12-23')
            ->assertExitCode(0);

        $this->assertSame(0.0, (float) DB::table('orders')->where('id', 1)->value('total'));
        $restoredRow = DB::table('order_total_orders')->where('order_id', 1)->where('discount_id', 10)->first();
        $this->assertNotNull($restoredRow);
        $this->assertSame(-8000.0, (float) $restoredRow->value);

        // Order 2 untouched (outside date window)
        $this->assertSame(15000.0, (float) DB::table('orders')->where('id', 2)->value('total'));
        $this->assertNull(DB::table('order_total_orders')->where('order_id', 2)->where('discount_id', 10)->first());
    }

    public function test_restores_coupon_from_usage_history_when_order_coupon_information_is_null(): void
    {
        DB::table('coupons')->insert([
            'id' => 10,
            'name' => 'CHRISTMAS PROMO',
            'code' => 'GDCXMAS',
            'coupon_type' => 'OrderBased',
            'type' => 'Fixed',
            'type_value' => 10000,
            'minimum_amount' => 200000,
        ]);

        $placedAt = '2026-12-22 10:00:00';

        // Order 3: coupon_information is NULL, but CouponUsageHistory exists from the same checkout
        DB::table('orders')->insert([
            'id' => 3,
            'order_id' => 'ORD-3',
            'app_id' => 5,
            'customer_type' => 'App\\Models\\WholesalesUser',
            'customer_id' => 42,
            'order_date' => '2026-12-22',
            'status_id' => 1,
            'total' => 25000,
            'coupon_information' => null,
            'voucher_information' => null,
            'created_at' => $placedAt,
            'updated_at' => $placedAt,
        ]);
        DB::table('order_products')->insert(['order_id' => 3, 'quantity' => 5, 'price' => 5000]);
        DB::table('order_total_orders')->insert(['order_id' => 3, 'name' => 'Sub Total', 'value' => 25000]);

        DB::table('coupon_usage_histories')->insert([
            'code' => 'GDCXMAS',
            'use_date' => $placedAt,
            'coupon_id' => 10,
            'app_id' => 5,
            'user_type_type' => 'App\\Models\\WholesalesUser',
            'user_type_id' => 42,
            'created_at' => $placedAt,
            'updated_at' => $placedAt,
        ]);

        $this->artisan('orders:restore-missing-coupons --from=2026-12-20 --to=2026-12-23')
            ->assertExitCode(0);

        $this->assertSame(15000.0, (float) DB::table('orders')->where('id', 3)->value('total'));
        $restoredRow = DB::table('order_total_orders')->where('order_id', 3)->where('discount_id', 10)->first();
        $this->assertNotNull($restoredRow);
        $this->assertSame(-10000.0, (float) $restoredRow->value);
        $this->assertNotNull(DB::table('orders')->where('id', 3)->value('coupon_information'));
    }
}

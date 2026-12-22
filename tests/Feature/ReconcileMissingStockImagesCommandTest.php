<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ReconcileMissingStockImagesCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.invoice_validation' => [
                'enabled' => true,
                'requeue_missing_images_url' => 'https://validation.generaldrugcentre.com/api/v1/stocks/requeue-missing-images',
                'api_key' => 'test-key',
                'timeout' => 5,
                'connect_timeout' => 2,
            ],
        ]);

        Schema::dropIfExists('stock_media');
        Schema::dropIfExists('media');
        Schema::dropIfExists('stocks');

        Schema::create('stocks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('local_stock_id')->nullable();
            $table->string('name')->nullable();
            $table->timestamps();
        });

        Schema::create('media', function (Blueprint $table) {
            $table->id();
            $table->string('file_name')->nullable();
            $table->timestamps();
        });

        Schema::create('stock_media', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('stock_id');
            $table->unsignedBigInteger('media_id')->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('stock_media');
        Schema::dropIfExists('media');
        Schema::dropIfExists('stocks');
        parent::tearDown();
    }

    public function test_sends_only_stocks_missing_valid_media_to_psgdc_tunnel(): void
    {
        // Stock 1: has valid stock_media + media (should NOT be sent)
        DB::table('stocks')->insert(['id' => 1, 'local_stock_id' => 1001, 'name' => 'Has Image']);
        DB::table('media')->insert(['id' => 50, 'file_name' => '1001.jpg']);
        DB::table('stock_media')->insert(['stock_id' => 1, 'media_id' => 50]);

        // Stock 2: no stock_media at all (SHOULD be sent)
        DB::table('stocks')->insert(['id' => 2, 'local_stock_id' => 1002, 'name' => 'No StockMedia']);

        // Stock 3: stock_media points to deleted media (SHOULD be sent)
        DB::table('stocks')->insert(['id' => 3, 'local_stock_id' => 1003, 'name' => 'Orphan StockMedia']);
        DB::table('stock_media')->insert(['stock_id' => 3, 'media_id' => 999]);

        Http::fake([
            'https://validation.generaldrugcentre.com/*' => Http::response([
                'status' => true,
                'dry_run' => false,
                'data' => [
                    'requested' => 2,
                    'found_with_path' => 2,
                    'missing_local_file' => 0,
                    'already_queued' => 0,
                    'skipped_cooldown' => 0,
                    'requeued' => 2,
                ],
            ], 200),
        ]);

        $this->artisan('stock:reconcile-images')
            ->assertExitCode(0);

        Http::assertSentCount(1);
        Http::assertSent(function ($request) {
            $ids = $request['local_stock_ids'];
            sort($ids);
            return $request->url() === 'https://validation.generaldrugcentre.com/api/v1/stocks/requeue-missing-images'
                && $request->hasHeader('X-API-KEY', 'test-key')
                && $ids === [1002, 1003]
                && $request['dry_run'] === false
                && $request['cooldown_minutes'] === 20;
        });
    }

    public function test_does_nothing_when_all_stocks_have_images(): void
    {
        DB::table('stocks')->insert(['id' => 1, 'local_stock_id' => 1001, 'name' => 'Has Image']);
        DB::table('media')->insert(['id' => 50, 'file_name' => '1001.jpg']);
        DB::table('stock_media')->insert(['stock_id' => 1, 'media_id' => 50]);

        Http::fake();

        $this->artisan('stock:reconcile-images')
            ->assertExitCode(0);

        Http::assertNothingSent();
    }
}

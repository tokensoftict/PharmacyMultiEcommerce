<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ApiRateLimitingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        \Illuminate\Support\Facades\Schema::dropIfExists('cache');
        \Illuminate\Support\Facades\Schema::create('cache', function (\Illuminate\Database\Schema\Blueprint $table) {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->integer('expiration');
        });
    }

    public function test_named_rate_limiters_are_registered(): void
    {
        foreach (['api', 'auth', 'otp', 'checkout-write', 'search'] as $name) {
            $this->assertNotNull(RateLimiter::limiter($name), "Rate limiter '{$name}' should be registered.");
        }
    }

    public function test_otp_rate_limiter_blocks_after_five_requests_with_429_json(): void
    {
        Route::middleware(['api', 'throttle:otp'])->post('/api/_test-otp', fn () => response()->json(['ok' => true]));

        for ($i = 0; $i < 5; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10'])
                ->postJson('/api/_test-otp', ['phone' => '0803000000' . $i])
                ->assertOk();
        }

        $response = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10'])
            ->postJson('/api/_test-otp', ['phone' => '08039999999']);

        $response->assertStatus(429)
            ->assertJson([
                'status' => false,
                'code' => 429,
            ])
            ->assertHeader('Retry-After');
    }

    public function test_api_rate_limiter_exempts_opay_webhook(): void
    {
        $limiter = RateLimiter::limiter('api');
        $request = \Illuminate\Http\Request::create('/api/opay/webhook', 'POST');

        $limit = $limiter($request);

        $this->assertSame(PHP_INT_MAX, $limit->maxAttempts);
    }
}

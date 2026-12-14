<?php

namespace Tests\Unit;

use App\Services\LocalSystem\CustomerPurchaseSummaryClient;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CustomerPurchaseSummaryClientTest extends TestCase
{
    private CustomerPurchaseSummaryClient $client;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'cache.default' => 'array',
            'services.invoice_validation' => [
                'enabled' => true,
                'purchase_summary_url' => 'https://validation.generaldrugcentre.com/api/v1/customer/purchase-summary',
                'api_key' => 'test-tunnel-key',
                'timeout' => 5,
                'connect_timeout' => 2,
            ],
        ]);
        Cache::flush();
        $this->client = new CustomerPurchaseSummaryClient();
    }

    private function fakeCheckoutUser(?int $localId = 456, ?string $phone = '08031234567'): object
    {
        return new class($localId, $phone) {
            public function __construct(private ?int $localId, private ?string $phone)
            {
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

    public function test_returns_total_and_caches_successful_response(): void
    {
        Http::fake([
            'https://validation.generaldrugcentre.com/*' => Http::response([
                'status' => true,
                'found' => true,
                'data' => [
                    'customer_id' => 456,
                    'total' => 154000.50,
                ],
            ], 200),
        ]);

        $user = $this->fakeCheckoutUser(456, '08031234567');
        $from = Carbon::parse('2026-11-01');
        $to = Carbon::parse('2026-11-30');

        $first = $this->client->getTotal($user, $from, $to, ['wholesales', 'bulksales']);
        $second = $this->client->getTotal($user, $from, $to, ['wholesales', 'bulksales']);

        $this->assertSame(154000.50, $first);
        $this->assertSame(154000.50, $second);
        Http::assertSentCount(1);

        Http::assertSent(function ($request) {
            return $request->url() === 'https://validation.generaldrugcentre.com/api/v1/customer/purchase-summary'
                && $request->hasHeader('X-API-KEY', 'test-tunnel-key')
                && $request['customer_id'] === 456
                && $request['phone_number'] === '08031234567'
                && $request['from_date'] === '2026-11-01'
                && $request['to_date'] === '2026-11-30'
                && $request['departments'] === ['wholesales', 'bulksales'];
        });
    }

    public function test_returns_null_when_tunnel_disabled_or_url_missing(): void
    {
        Http::fake();
        config(['services.invoice_validation.enabled' => false]);

        $result = $this->client->getTotal($this->fakeCheckoutUser(), Carbon::now(), Carbon::now());

        $this->assertNull($result);
        Http::assertNothingSent();
    }

    public function test_returns_null_when_customer_has_no_identifiers(): void
    {
        Http::fake();

        $result = $this->client->getTotal($this->fakeCheckoutUser(null, null), Carbon::now(), Carbon::now());

        $this->assertNull($result);
        Http::assertNothingSent();
    }

    public function test_returns_null_on_server_error_or_connection_exception(): void
    {
        Http::fake([
            '*' => Http::response(['message' => 'Server Error'], 500),
        ]);

        $this->assertNull(
            $this->client->getTotal($this->fakeCheckoutUser(), Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'))
        );

        Cache::flush();
        Http::fake(function () {
            throw new ConnectionException('Connection timed out');
        });

        $this->assertNull(
            $this->client->getTotal($this->fakeCheckoutUser(), Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'))
        );
    }

    public function test_returns_null_on_malformed_body(): void
    {
        Http::fake([
            '*' => Http::response(['status' => true, 'data' => ['unexpected' => true]], 200),
        ]);

        $this->assertNull(
            $this->client->getTotal($this->fakeCheckoutUser(), Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'))
        );
    }
}

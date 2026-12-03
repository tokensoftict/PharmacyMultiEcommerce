<?php

namespace Tests\Feature;

use App\Enums\KafkaAction;
use App\Enums\KafkaTopics;
use App\Models\OpayPosTerminal;
use App\Models\OpaySetting;
use App\Models\OpayTnTransaction;
use App\Services\Kafka\ProcessGeneralService;
use App\Services\Opay\OpayRsaCrypto;
use App\Services\Opay\OpayTnPollingService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Junges\Kafka\Facades\Kafka;
use Junges\Kafka\Message\ConsumedMessage;
use Junges\Kafka\Message\Message;
use Tests\TestCase;

class OpayTnPollingTest extends TestCase
{
    private OpayRsaCrypto $crypto;
    private array $merchantKeys;
    private array $opayKeys;
    private OpaySetting $setting;

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate', [
            '--path' => 'database/migrations/2026_11_24_120000_create_opay_settings_table.php',
        ]);
        $this->artisan('migrate', [
            '--path' => 'database/migrations/2026_12_03_180000_create_opay_pos_and_tn_tables.php',
        ]);

        config(['cache.default' => 'array']);

        $this->crypto = app(OpayRsaCrypto::class);
        $this->merchantKeys = $this->crypto->generateKeyPair(1024);
        $this->opayKeys = $this->crypto->generateKeyPair(1024);

        $this->setting = OpaySetting::create([
            'is_enabled' => true,
            'tn_polling_enabled' => true,
            'poll_interval_seconds' => 5,
            'poll_safe_floor_seconds' => 5,
            'poll_consecutive_successes' => 0,
            'poll_rate_limit_hits' => 0,
            'environment' => 'live',
            'base_url' => 'https://payapi.opayweb.com',
            'api_version' => 'V1.0.1',
            'head_merchant_id' => '256622040884147',
            'merchant_id' => '256622040884148',
            'client_auth_key' => '9a2ca7297afd493a84d7a538a04e210m',
            'opay_public_key' => $this->opayKeys['public_key_pem'],
            'merchant_public_key' => $this->merchantKeys['public_key_pem'],
            'merchant_private_key' => $this->merchantKeys['private_key_pem'],
            'key_bits' => 1024,
        ]);
    }

    public function test_general_kafka_consumer_syncs_and_updates_opay_pos_terminals(): void
    {
        $createMsg = new ConsumedMessage(
            topicName: KafkaTopics::GENERAL,
            partition: 0,
            headers: [],
            body: [[
                'KAFKA_ACTION' => KafkaAction::CREATE_OPAY_POS,
                'data' => [
                    'local_id' => 10,
                    'name' => 'Counter POS 1',
                    'merchant_id' => '256622040884148',
                    'sn' => 'POS-SN-001',
                    'tn' => '6123456789',
                    'status' => 1,
                    'local_user_id' => 7,
                    'user_name' => 'Alice',
                ],
            ]],
            key: 'PSGDC',
            offset: 0,
            timestamp: time(),
        );

        ProcessGeneralService::handle($createMsg);

        $pos = OpayPosTerminal::where('local_id', 10)->firstOrFail();
        $this->assertSame('Counter POS 1', $pos->name);
        $this->assertTrue($pos->status);
        $this->assertSame(7, $pos->local_user_id);

        // Update reassigns user and disables terminal
        $updateMsg = new ConsumedMessage(
            topicName: KafkaTopics::GENERAL,
            partition: 0,
            headers: [],
            body: [[
                'KAFKA_ACTION' => KafkaAction::UPDATE_OPAY_POS,
                'data' => [
                    'local_id' => 10,
                    'name' => 'Counter POS 1',
                    'merchant_id' => '256622040884148',
                    'sn' => 'POS-SN-001',
                    'tn' => '6123456789',
                    'status' => 0,
                    'local_user_id' => 9,
                    'user_name' => 'Bob',
                ],
            ]],
            key: 'PSGDC',
            offset: 1,
            timestamp: time(),
        );

        ProcessGeneralService::handle($updateMsg);

        $pos->refresh();
        $this->assertFalse($pos->status);
        $this->assertSame(9, $pos->local_user_id);
        $this->assertSame('Bob', $pos->user_name);
    }

    public function test_poller_paginates_deduplicates_by_pay_no_and_publishes_to_kafka(): void
    {
        Kafka::fake();

        OpayPosTerminal::create([
            'local_id' => 1,
            'name' => 'POS A',
            'merchant_id' => '256622040884148',
            'sn' => 'POS-SN-A',
            'tn' => '6111111111',
            'status' => true,
            'local_user_id' => 21,
            'user_name' => 'Alice',
        ]);

        OpayPosTerminal::create([
            'local_id' => 2,
            'name' => 'POS Disabled',
            'merchant_id' => '256622040884148',
            'sn' => 'POS-SN-DISABLED',
            'tn' => '6222222222',
            'status' => false,
            'local_user_id' => 22,
            'user_name' => 'Bob',
        ]);

        $callCount = 0;
        Http::fake(function (Request $request) use (&$callCount) {
            $callCount++;
            $decrypted = $this->decryptRequest($request);

            // Disabled terminal must never be queried
            $this->assertSame('POS-SN-A', $decrypted['sn']);
            $this->assertSame('256622040884147', $decrypted['headMerchantId']);

            if ((int) $decrypted['pageNum'] === 1) {
                return $this->encryptedResponse([
                    'records' => [
                        [
                            'payNo' => 'PAY-001',
                            'orderNo' => 'ORD-001',
                            'outOrderNo' => 'OUT-001',
                            'headMerchantId' => '256622040884147',
                            'merchantId' => '256622040884148',
                            'sn' => 'POS-SN-A',
                            'tn' => '6111111111',
                            'status' => 'SUCCESS',
                            'amount' => '150.00',
                            'currency' => 'NGN',
                            'senderName' => 'John',
                            'rrn' => 'RRN-001',
                        ],
                    ],
                    'total' => 2,
                    'pageNum' => 1,
                    'pageSize' => 100,
                    'hasMore' => true,
                ]);
            }

            return $this->encryptedResponse([
                'records' => [
                    [
                        'payNo' => 'PAY-002',
                        'orderNo' => 'ORD-002',
                        'outOrderNo' => 'OUT-002',
                        'headMerchantId' => '256622040884147',
                        'merchantId' => '256622040884148',
                        'sn' => 'POS-SN-A',
                        'tn' => '6111111111',
                        'status' => 'SUCCESS',
                        'amount' => '250.00',
                        'currency' => 'NGN',
                        'senderName' => 'Jane',
                        'rrn' => 'RRN-002',
                    ],
                ],
                'total' => 2,
                'pageNum' => 2,
                'pageSize' => 100,
                'hasMore' => false,
            ]);
        });

        $poller = app(OpayTnPollingService::class);
        $now = CarbonImmutable::parse('2026-12-03 14:00:00', 'Africa/Lagos');

        $firstRun = $poller->pollCycle($now);
        $this->assertSame(1, $firstRun['terminals_polled']);
        $this->assertSame(2, $firstRun['new_transactions']);
        $this->assertSame(2, $firstRun['kafka_published']);
        $this->assertSame(2, $callCount);
        $this->assertSame(2, OpayTnTransaction::count());

        Kafka::assertPublishedOn(
            KafkaTopics::OPAY_KAFKA_TOPIC,
            null,
            fn (Message $m): bool => ($m->getBody()['action'] ?? null) === KafkaAction::OPAY_TN_TRANSACTION
                && ($m->getBody()['transaction']['pay_no'] ?? null) === 'PAY-002'
                && ($m->getBody()['transaction']['local_user_id'] ?? null) === 21
        );

        // Second poll returning same records produces 0 new transactions and 0 new Kafka publishes
        $secondRun = $poller->pollCycle($now->addSeconds(5));
        $this->assertSame(0, $secondRun['new_transactions']);
        $this->assertSame(2, OpayTnTransaction::count());
    }

    public function test_smart_poller_auto_adjusts_on_rate_limit_and_recovers_to_learned_safe_floor(): void
    {
        Kafka::fake();
        config(['opay.tn_polling.recovery_clean_cycles' => 3]);

        OpayPosTerminal::create([
            'local_id' => 1,
            'name' => 'POS A',
            'merchant_id' => '256622040884148',
            'sn' => 'POS-SN-A',
            'tn' => '6111111111',
            'status' => true,
            'local_user_id' => 21,
        ]);

        // 1. OPay returns HTTP 429 with Retry-After: 12 -> interval & safe floor auto-adjust
        // 2. Then returns healthy empty records for 3 consecutive clean cycles -> interval recovers toward learned safe floor
        Http::fake([
            '*' => Http::sequence()
                ->push(['code' => '00003', 'message' => 'Too many requests'], 429, ['Retry-After' => '12'])
                ->pushResponse($this->encryptedResponse(['records' => [], 'total' => 0, 'pageNum' => 1, 'pageSize' => 100, 'hasMore' => false]))
                ->pushResponse($this->encryptedResponse(['records' => [], 'total' => 0, 'pageNum' => 1, 'pageSize' => 100, 'hasMore' => false]))
                ->pushResponse($this->encryptedResponse(['records' => [], 'total' => 0, 'pageNum' => 1, 'pageSize' => 100, 'hasMore' => false])),
        ]);

        $poller = app(OpayTnPollingService::class);
        $now = CarbonImmutable::parse('2026-12-03 14:00:00', 'Africa/Lagos');

        $hit = $poller->pollCycle($now);
        $this->assertTrue($hit['rate_limited']);
        $this->assertGreaterThanOrEqual(12, $hit['interval_seconds']);
        $this->assertGreaterThan(5, $hit['safe_floor_seconds']);

        $learnedFloor = $hit['safe_floor_seconds'];
        $backedOffInterval = $hit['interval_seconds'];

        $c1 = $poller->pollCycle($now->addSeconds(15));
        $c2 = $poller->pollCycle($now->addSeconds(30));
        $c3 = $poller->pollCycle($now->addSeconds(45));

        $this->assertFalse($c3['rate_limited']);
        $this->assertLessThan($backedOffInterval, $c3['interval_seconds']);
        // Respects the learned safe floor so it doesn't drop straight back to 5s and trigger 429 again
        $this->assertGreaterThanOrEqual($learnedFloor, $c3['interval_seconds']);
    }

    public function test_terminal_config_error_uses_per_terminal_backoff_without_changing_global_interval(): void
    {
        Kafka::fake();

        $badPos = OpayPosTerminal::create([
            'local_id' => 1,
            'name' => 'Bad POS',
            'merchant_id' => '9999999999',
            'sn' => 'POS-BAD',
            'tn' => '6111111111',
            'status' => true,
        ]);

        $goodPos = OpayPosTerminal::create([
            'local_id' => 2,
            'name' => 'Good POS',
            'merchant_id' => '256622040884148',
            'sn' => 'POS-GOOD',
            'tn' => '6222222222',
            'status' => true,
        ]);

        Http::fake(function (Request $request) {
            $decrypted = $this->decryptRequest($request);
            if ($decrypted['sn'] === 'POS-BAD') {
                return Http::response(['code' => 'C_1115', 'message' => 'not within same relationship'], 200);
            }

            return $this->encryptedResponse(['records' => [], 'total' => 0, 'pageNum' => 1, 'pageSize' => 100, 'hasMore' => false]);
        });

        $poller = app(OpayTnPollingService::class);
        $res = $poller->pollCycle(CarbonImmutable::parse('2026-12-03 14:00:00', 'Africa/Lagos'));

        $this->assertFalse($res['rate_limited']);
        $this->assertSame(5, $res['interval_seconds']);
        $this->assertSame(1, $res['terminals_polled']); // Good POS still polled

        $badPos->refresh();
        $goodPos->refresh();
        $this->assertSame('error', $badPos->last_poll_status);
        $this->assertNotNull($badPos->next_poll_at);
        $this->assertSame('ok', $goodPos->last_poll_status);
    }

    public function test_reenabled_terminal_backfills_from_last_polled_date_and_artisan_commands_succeed(): void
    {
        Kafka::fake();

        OpayPosTerminal::create([
            'local_id' => 1,
            'name' => 'POS Reenabled',
            'merchant_id' => '256622040884148',
            'sn' => 'POS-RE',
            'tn' => '6111111111',
            'status' => true,
            'last_polled_at' => CarbonImmutable::parse('2026-12-01 10:00:00', 'Africa/Lagos'),
        ]);

        $seenStartTimes = [];
        Http::fake(function (Request $request) use (&$seenStartTimes) {
            $decrypted = $this->decryptRequest($request);
            $seenStartTimes[] = $decrypted['startTime'];
            $this->assertSame(CarbonImmutable::now('Africa/Lagos')->format('Ymd'), $decrypted['endTime']);

            return $this->encryptedResponse(['records' => [], 'total' => 0, 'pageNum' => 1, 'pageSize' => 100, 'hasMore' => false]);
        });

        $this->artisan('opay:poll-tn-transactions --once')->assertSuccessful();
        $this->artisan('opay:reconcile-tn-transactions --days=2')->assertSuccessful();

        $this->assertSame([
            '20261201',
            CarbonImmutable::now('Africa/Lagos')->subDay()->format('Ymd'),
        ], $seenStartTimes);
    }

    private function decryptRequest(Request $request): array
    {
        $body = $request->data();

        return json_decode(
            $this->crypto->decryptByPrivateKey($body['paramContent'], $this->opayKeys['private_key_pem']),
            true
        );
    }

    private function encryptedResponse(array $payload)
    {
        $encryptedData = $this->crypto->encryptByPublicKey(
            $this->crypto->canonicalJson($payload),
            $this->merchantKeys['public_key_pem'],
        );

        $envelope = [
            'code' => '00000',
            'message' => 'SUCCESSFUL',
            'timestamp' => '1733245000000',
            'data' => $encryptedData,
        ];
        $envelope['sign'] = $this->crypto->sign(
            $this->crypto->buildResponseSignatureContent($envelope),
            $this->opayKeys['private_key_pem'],
        );

        return Http::response($envelope, 200);
    }
}

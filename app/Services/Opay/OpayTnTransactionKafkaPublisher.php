<?php

namespace App\Services\Opay;

use App\Enums\KafkaAction;
use App\Enums\KafkaEvent;
use App\Enums\KafkaTopics;
use App\Models\OpayTnTransaction;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Junges\Kafka\Facades\Kafka;
use Junges\Kafka\Message\Message;
use Throwable;

/**
 * Publishes newly discovered OPay TN transactions from `mystore` to Kafka
 * so `PSGeneralDrugCentreKafka` persists them in `opay_tn_transactions`.
 */
class OpayTnTransactionKafkaPublisher
{
    public function buildPayload(OpayTnTransaction $transaction): array
    {
        return [
            'action' => KafkaAction::OPAY_TN_TRANSACTION,
            'transaction' => [
                'mystore_tn_transaction_id' => $transaction->id,
                'pos_local_id' => $transaction->pos_local_id,
                'local_user_id' => $transaction->local_user_id,
                'user_name' => $transaction->user_name,
                'pay_no' => $transaction->pay_no,
                'order_no' => $transaction->order_no,
                'out_order_no' => $transaction->out_order_no,
                'head_merchant_id' => $transaction->head_merchant_id,
                'merchant_id' => $transaction->merchant_id,
                'sn' => $transaction->sn,
                'tn' => $transaction->tn,
                'status' => $transaction->status,
                'amount' => $transaction->amount,
                'currency' => $transaction->currency,
                'sender_name' => $transaction->sender_name,
                'sender_bank' => $transaction->sender_bank,
                'sender_account' => $transaction->sender_account,
                'recipient_name' => $transaction->recipient_name,
                'receipt_bank' => $transaction->receipt_bank,
                'receipt_account' => $transaction->receipt_account,
                'remark' => $transaction->remark,
                'transaction_time' => $transaction->transaction_time,
                'completed_time' => $transaction->completed_time,
                'rrn' => $transaction->rrn,
                'raw_payload' => $transaction->raw_payload,
            ],
        ];
    }

    public function publish(OpayTnTransaction $transaction): bool
    {
        if (! config('opay.kafka.enabled', true)) {
            return false;
        }

        $topic = (string) config('opay.kafka.topic', KafkaTopics::OPAY_KAFKA_TOPIC);
        $body = $this->buildPayload($transaction);

        $message = new Message(
            headers: [
                'event' => KafkaEvent::ONLINE_PUSH,
                'action' => KafkaAction::OPAY_TN_TRANSACTION,
                'source' => 'mystore-opay-tn-poller',
            ],
            body: $body,
            key: (string) config('app.KAFKA_HEADER_KEY', 'PSGDC'),
        );

        try {
            Kafka::publish()
                ->onTopic($topic)
                ->withMessage($message)
                ->send();

            $this->updateStatus($transaction, $topic, 'sent', null);

            return true;
        } catch (Throwable $e) {
            Log::error('[OPay TN Kafka] Failed to publish TN transaction to Kafka', [
                'topic' => $topic,
                'pay_no' => $transaction->pay_no,
                'pos_local_id' => $transaction->pos_local_id,
                'error' => $e->getMessage(),
            ]);

            $this->updateStatus($transaction, $topic, 'failed', $e->getMessage());

            return false;
        }
    }

    private function updateStatus(OpayTnTransaction $transaction, string $topic, string $status, ?string $error): void
    {
        if (! $transaction->exists || ! Schema::hasColumn('opay_tn_transactions', 'kafka_status')) {
            return;
        }

        try {
            $transaction->forceFill([
                'kafka_topic' => $topic,
                'kafka_status' => $status,
                'kafka_forwarded_at' => $status === 'sent' ? now() : $transaction->kafka_forwarded_at,
                'kafka_error' => $error,
            ])->save();
        } catch (Throwable $e) {
            Log::warning('[OPay TN Kafka] Could not update kafka_status: ' . $e->getMessage());
        }
    }
}

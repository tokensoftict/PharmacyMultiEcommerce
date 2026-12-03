<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OpayTnTransaction extends Model
{
    protected $table = 'opay_tn_transactions';

    protected $fillable = [
        'opay_pos_terminal_id',
        'pos_local_id',
        'local_user_id',
        'user_name',
        'pay_no',
        'order_no',
        'out_order_no',
        'head_merchant_id',
        'merchant_id',
        'sn',
        'tn',
        'status',
        'amount',
        'currency',
        'sender_name',
        'sender_bank',
        'sender_account',
        'recipient_name',
        'receipt_bank',
        'receipt_account',
        'remark',
        'transaction_time',
        'completed_time',
        'rrn',
        'raw_payload',
        'kafka_topic',
        'kafka_status',
        'kafka_forwarded_at',
        'kafka_error',
    ];

    protected function casts(): array
    {
        return [
            'opay_pos_terminal_id' => 'int',
            'pos_local_id' => 'int',
            'local_user_id' => 'int',
            'raw_payload' => 'array',
            'kafka_forwarded_at' => 'datetime',
        ];
    }

    public function terminal(): BelongsTo
    {
        return $this->belongsTo(OpayPosTerminal::class, 'opay_pos_terminal_id');
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OpayPosTerminal extends Model
{
    protected $table = 'opay_pos_terminals';

    protected $fillable = [
        'local_id',
        'name',
        'merchant_id',
        'sn',
        'tn',
        'status',
        'local_user_id',
        'user_name',
        'notes',
        'last_polled_at',
        'last_poll_status',
        'last_poll_error',
        'next_poll_at',
        'consecutive_poll_failures',
        'last_new_transaction_at',
    ];

    protected function casts(): array
    {
        return [
            'local_id' => 'int',
            'status' => 'bool',
            'local_user_id' => 'int',
            'last_polled_at' => 'datetime',
            'next_poll_at' => 'datetime',
            'consecutive_poll_failures' => 'int',
            'last_new_transaction_at' => 'datetime',
        ];
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(OpayTnTransaction::class, 'opay_pos_terminal_id');
    }

    public function scopeEnabled($query)
    {
        return $query->where('status', true);
    }
}

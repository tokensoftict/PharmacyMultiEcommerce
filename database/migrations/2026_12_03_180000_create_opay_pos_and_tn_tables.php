<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('opay_pos_terminals')) {
            Schema::create('opay_pos_terminals', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('local_id')->unique();
                $table->string('name', 120);
                $table->string('merchant_id', 64)->index();
                $table->string('sn', 64)->unique();
                $table->string('tn', 32)->index();
                $table->boolean('status')->default(true)->index();
                $table->unsignedBigInteger('local_user_id')->nullable()->index();
                $table->string('user_name', 255)->nullable();
                $table->text('notes')->nullable();
                $table->timestamp('last_polled_at')->nullable();
                $table->string('last_poll_status', 32)->nullable();
                $table->text('last_poll_error')->nullable();
                $table->timestamp('next_poll_at')->nullable()->index();
                $table->unsignedInteger('consecutive_poll_failures')->default(0);
                $table->timestamp('last_new_transaction_at')->nullable();
                $table->timestamps();

                $table->unique(['merchant_id', 'sn', 'tn'], 'mystore_opay_pos_merchant_sn_tn_unique');
            });
        }

        if (! Schema::hasTable('opay_tn_transactions')) {
            Schema::create('opay_tn_transactions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('opay_pos_terminal_id')->nullable()->index();
                $table->unsignedBigInteger('pos_local_id')->nullable()->index();
                $table->unsignedBigInteger('local_user_id')->nullable()->index();
                $table->string('user_name', 255)->nullable();

                $table->string('pay_no', 128)->unique();
                $table->string('order_no', 128)->nullable()->index();
                $table->string('out_order_no', 128)->nullable()->index();
                $table->string('head_merchant_id', 64)->nullable();
                $table->string('merchant_id', 64)->nullable()->index();
                $table->string('sn', 64)->nullable()->index();
                $table->string('tn', 32)->nullable()->index();
                $table->string('status', 32)->default('SUCCESS')->index();
                $table->string('amount', 32)->nullable();
                $table->string('currency', 16)->default('NGN');
                $table->string('sender_name', 255)->nullable();
                $table->string('sender_bank', 128)->nullable();
                $table->string('sender_account', 64)->nullable();
                $table->string('recipient_name', 255)->nullable();
                $table->string('receipt_bank', 128)->nullable();
                $table->string('receipt_account', 64)->nullable();
                $table->string('remark', 500)->nullable();
                $table->string('transaction_time', 64)->nullable();
                $table->string('completed_time', 64)->nullable();
                $table->string('rrn', 128)->nullable()->index();
                $table->json('raw_payload')->nullable();

                $table->string('kafka_topic', 64)->nullable();
                $table->string('kafka_status', 32)->nullable()->index();
                $table->timestamp('kafka_forwarded_at')->nullable();
                $table->text('kafka_error')->nullable();

                $table->timestamps();

                $table->foreign('opay_pos_terminal_id')
                    ->references('id')
                    ->on('opay_pos_terminals')
                    ->nullOnDelete();
            });
        }

        if (Schema::hasTable('opay_settings')) {
            Schema::table('opay_settings', function (Blueprint $table) {
                if (! Schema::hasColumn('opay_settings', 'tn_polling_enabled')) {
                    $table->boolean('tn_polling_enabled')->default(true)->after('is_enabled');
                }
                if (! Schema::hasColumn('opay_settings', 'poll_interval_seconds')) {
                    $table->unsignedInteger('poll_interval_seconds')->default(5)->after('tn_polling_enabled');
                }
                if (! Schema::hasColumn('opay_settings', 'poll_safe_floor_seconds')) {
                    $table->unsignedInteger('poll_safe_floor_seconds')->default(5)->after('poll_interval_seconds');
                }
                if (! Schema::hasColumn('opay_settings', 'poll_consecutive_successes')) {
                    $table->unsignedInteger('poll_consecutive_successes')->default(0)->after('poll_safe_floor_seconds');
                }
                if (! Schema::hasColumn('opay_settings', 'poll_rate_limit_hits')) {
                    $table->unsignedInteger('poll_rate_limit_hits')->default(0)->after('poll_consecutive_successes');
                }
                if (! Schema::hasColumn('opay_settings', 'poll_last_rate_limited_at')) {
                    $table->timestamp('poll_last_rate_limited_at')->nullable()->after('poll_rate_limit_hits');
                }
                if (! Schema::hasColumn('opay_settings', 'poll_auto_adjusted_reason')) {
                    $table->string('poll_auto_adjusted_reason', 500)->nullable()->after('poll_last_rate_limited_at');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('opay_settings')) {
            Schema::table('opay_settings', function (Blueprint $table) {
                $cols = array_filter([
                    'tn_polling_enabled',
                    'poll_interval_seconds',
                    'poll_safe_floor_seconds',
                    'poll_consecutive_successes',
                    'poll_rate_limit_hits',
                    'poll_last_rate_limited_at',
                    'poll_auto_adjusted_reason',
                ], static fn (string $c): bool => Schema::hasColumn('opay_settings', $c));
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }

        Schema::dropIfExists('opay_tn_transactions');
        Schema::dropIfExists('opay_pos_terminals');
    }
};

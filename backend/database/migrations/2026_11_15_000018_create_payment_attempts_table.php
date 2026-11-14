<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')
                ->constrained('orders')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->string('idempotency_key', 128)
                ->collation('utf8mb4_0900_as_cs');
            $table->string('method', 32);
            $table->string('attempt_status', 16);
            $table->dateTime('attempted_at', 6);
            $table->string('failure_reason', 255)->nullable();
            $table->dateTime('success_confirmed_at', 6)->nullable();
            $table->unsignedBigInteger('pending_order_id')
                ->nullable()
                ->virtualAs("CASE WHEN attempt_status = 'Pending' THEN order_id ELSE NULL END");

            $table->unique(
                ['order_id', 'idempotency_key'],
                'payment_attempts_order_id_idempotency_key_unique'
            );
            $table->unique('pending_order_id', 'payment_attempts_pending_order_id_unique');
            $table->index(
                ['order_id', 'attempted_at'],
                'payment_attempts_order_id_attempted_at_index'
            );
            $table->index(
                ['attempt_status', 'success_confirmed_at'],
                'payment_attempts_status_success_confirmed_at_index'
            );
        });

        DB::statement(
            'ALTER TABLE payment_attempts ' .
            'ADD CONSTRAINT payment_attempts_attempt_status_check ' .
            "CHECK (attempt_status IN ('Pending', 'Paid', 'Failed'))"
        );
    }

    public function down(): void
    {
        DB::statement(
            'ALTER TABLE payment_attempts ' .
            'DROP CHECK payment_attempts_attempt_status_check'
        );

        Schema::dropIfExists('payment_attempts');
    }
};

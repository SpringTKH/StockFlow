<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('checkout_idempotency', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')
                ->constrained('users')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->string('idempotency_key', 128)
                ->collation('utf8mb4_0900_as_cs');
            $table->binary('intent_fingerprint', 32, true);
            $table->foreignId('order_id')
                ->nullable()
                ->constrained('orders')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->unique(
                ['customer_id', 'idempotency_key'],
                'checkout_idempotency_customer_id_key_unique'
            );
            $table->index('order_id', 'checkout_idempotency_order_id_index');
        });

        DB::statement(
            'ALTER TABLE checkout_idempotency ' .
            'ADD CONSTRAINT checkout_idempotency_key_ascii_check ' .
            'CHECK (CHAR_LENGTH(idempotency_key) = OCTET_LENGTH(idempotency_key))'
        );
    }

    public function down(): void
    {
        DB::statement(
            'ALTER TABLE checkout_idempotency ' .
            'DROP CHECK checkout_idempotency_key_ascii_check'
        );

        Schema::dropIfExists('checkout_idempotency');
    }
};

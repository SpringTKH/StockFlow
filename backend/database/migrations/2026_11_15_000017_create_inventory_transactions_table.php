<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventory_id')
                ->constrained('inventories')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreignId('user_id')
                ->nullable()
                ->constrained('users')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreignId('order_id')
                ->nullable()
                ->constrained('orders')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->string('reference_number', 19);
            $table->string('transaction_type', 32);
            $table->string('movement_direction', 3);
            $table->unsignedInteger('quantity');
            $table->string('idempotency_key', 128)
                ->nullable()
                ->collation('utf8mb4_0900_as_cs');
            $table->string('reason', 500)->nullable();
            $table->foreignId('reversal_of_transaction_id')->nullable();
            $table->foreignId('restores_transaction_id')->nullable();
            $table->dateTime('created_at', 6);

            $table->unique('reference_number', 'inventory_transactions_reference_number_unique');
            $table->unique('idempotency_key', 'inventory_transactions_idempotency_key_unique');
            $table->unique(
                'reversal_of_transaction_id',
                'inventory_transactions_reversal_of_transaction_id_unique'
            );
            $table->unique(
                'restores_transaction_id',
                'inventory_transactions_restores_transaction_id_unique'
            );

            $table->foreign('reversal_of_transaction_id')
                ->references('id')
                ->on('inventory_transactions')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreign('restores_transaction_id')
                ->references('id')
                ->on('inventory_transactions')
                ->restrictOnDelete()
                ->restrictOnUpdate();

            $table->index('inventory_id', 'inventory_transactions_inventory_id_index');
            $table->index('user_id', 'inventory_transactions_user_id_index');
            $table->index('order_id', 'inventory_transactions_order_id_index');
        });

        DB::statement(
            'ALTER TABLE inventory_transactions ' .
            "ADD CONSTRAINT inventory_transactions_type_check CHECK (transaction_type IN " .
            "('Stock In', 'Stock Out', 'Stock Adjustment', 'Sales Deduction', 'Cancellation Restoration')), " .
            "ADD CONSTRAINT inventory_transactions_direction_check CHECK (movement_direction IN ('IN', 'OUT')), " .
            'ADD CONSTRAINT inventory_transactions_quantity_positive_check CHECK (quantity > 0), ' .
            'ADD CONSTRAINT inventory_transactions_idempotency_key_ascii_check ' .
            'CHECK (idempotency_key IS NULL OR ' .
            'CHAR_LENGTH(idempotency_key) = OCTET_LENGTH(idempotency_key)), ' .
            'ADD CONSTRAINT inventory_transactions_references_exclusive_check ' .
            'CHECK (reversal_of_transaction_id IS NULL OR restores_transaction_id IS NULL)'
        );
    }

    public function down(): void
    {
        DB::statement(
            'ALTER TABLE inventory_transactions ' .
            'DROP CHECK inventory_transactions_type_check, ' .
            'DROP CHECK inventory_transactions_direction_check, ' .
            'DROP CHECK inventory_transactions_quantity_positive_check, ' .
            'DROP CHECK inventory_transactions_idempotency_key_ascii_check, ' .
            'DROP CHECK inventory_transactions_references_exclusive_check'
        );

        Schema::dropIfExists('inventory_transactions');
    }
};

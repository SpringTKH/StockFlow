<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')
                ->constrained('users')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreignId('cancelled_by')
                ->nullable()
                ->constrained('users')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->string('order_status', 16);
            $table->string('payment_status', 16);
            $table->char('order_currency', 3);
            $table->decimal('subtotal', 12, 2);
            $table->decimal('shipping_fee_snapshot', 12, 2);
            $table->decimal('total', 12, 2);
            $table->string('cancellation_reason', 500)->nullable();
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);

            $table->foreign('order_currency')
                ->references('currency_code')
                ->on('currencies')
                ->restrictOnDelete()
                ->restrictOnUpdate();

            $table->index(['customer_id', 'created_at'], 'orders_customer_id_created_at_index');
            $table->index(['order_status', 'created_at'], 'orders_order_status_created_at_index');
            $table->index('cancelled_by', 'orders_cancelled_by_index');
            $table->index('order_currency', 'orders_order_currency_index');
        });

        DB::statement(
            'ALTER TABLE orders ' .
            'ADD CONSTRAINT orders_total_matches_components_check ' .
            'CHECK (total = subtotal + shipping_fee_snapshot), ' .
            'ADD CONSTRAINT orders_cancelled_requires_reason_check ' .
            "CHECK (order_status <> 'Cancelled' OR " .
            "(cancellation_reason IS NOT NULL AND TRIM(cancellation_reason) <> ''))"
        );
    }

    public function down(): void
    {
        DB::statement(
            'ALTER TABLE orders ' .
            'DROP CHECK orders_total_matches_components_check, ' .
            'DROP CHECK orders_cancelled_requires_reason_check'
        );

        Schema::dropIfExists('orders');
    }
};

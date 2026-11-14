<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')
                ->constrained('orders')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreignId('product_id')
                ->constrained('products')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->unsignedInteger('quantity');
            $table->string('product_name_snapshot', 255);
            $table->string('sku_snapshot', 64);
            $table->decimal('unit_price_snapshot', 12, 2);
            $table->char('currency_code', 3);

            $table->index('order_id', 'order_items_order_id_index');
            $table->index('product_id', 'order_items_product_id_index');
        });

        DB::statement(
            'ALTER TABLE order_items ADD CONSTRAINT order_items_quantity_positive_check ' .
            'CHECK (quantity > 0)'
        );
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE order_items DROP CHECK order_items_quantity_positive_check');

        Schema::dropIfExists('order_items');
    }
};

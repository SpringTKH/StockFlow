<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cart_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cart_id')
                ->constrained('carts')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->foreignId('product_id')
                ->constrained('products')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->unsignedInteger('quantity');

            $table->unique(['cart_id', 'product_id'], 'cart_items_cart_id_product_id_unique');
            $table->index('product_id', 'cart_items_product_id_index');
        });

        DB::statement(
            'ALTER TABLE cart_items ADD CONSTRAINT cart_items_quantity_positive_check ' .
            'CHECK (quantity > 0)'
        );
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE cart_items DROP CHECK cart_items_quantity_positive_check');

        Schema::dropIfExists('cart_items');
    }
};

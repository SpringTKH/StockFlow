<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')
                ->constrained('products')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->char('currency_code', 3);
            $table->decimal('selling_price', 12, 2);
            $table->decimal('cost_price', 12, 2);
            $table->unsignedInteger('price_version')->default(1);

            $table->unique(
                ['product_id', 'currency_code'],
                'product_prices_product_id_currency_code_unique'
            );
            $table->index('currency_code', 'product_prices_currency_code_index');
            $table->foreign('currency_code')
                ->references('currency_code')
                ->on('currencies')
                ->restrictOnDelete()
                ->restrictOnUpdate();
        });

        DB::statement(
            'ALTER TABLE product_prices ' .
            'ADD CONSTRAINT product_prices_selling_price_nonnegative_check CHECK (selling_price >= 0), ' .
            'ADD CONSTRAINT product_prices_cost_price_nonnegative_check CHECK (cost_price >= 0)'
        );
    }

    public function down(): void
    {
        DB::statement(
            'ALTER TABLE product_prices ' .
            'DROP CHECK product_prices_selling_price_nonnegative_check, ' .
            'DROP CHECK product_prices_cost_price_nonnegative_check'
        );

        Schema::dropIfExists('product_prices');
    }
};

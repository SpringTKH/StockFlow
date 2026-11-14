<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')
                ->constrained('products')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->unsignedInteger('current_stock')->default(0);

            $table->unique('product_id', 'inventories_product_id_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventories');
    }
};

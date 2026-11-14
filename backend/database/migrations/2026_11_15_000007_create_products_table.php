<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_id')
                ->constrained('categories')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->string('name', 255);
            $table->string('sku', 64)
                ->charset('utf8mb4')
                ->collation('utf8mb4_0900_as_ci')
                ->unique('products_sku_unique');
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        DB::statement(
            'ALTER TABLE products ADD CONSTRAINT products_sku_ascii_check ' .
            'CHECK (CHAR_LENGTH(sku) = OCTET_LENGTH(sku))'
        );
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE products DROP CHECK products_sku_ascii_check');

        Schema::dropIfExists('products');
    }
};

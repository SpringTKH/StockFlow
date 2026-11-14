<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->boolean('is_active')->default(true);
        });

        Schema::table('categories', function (Blueprint $table) {
            $table->string('active_category_name', 255)
                ->nullable()
                ->collation('utf8mb4_0900_as_ci')
                ->virtualAs('CASE WHEN is_active = TRUE THEN LOWER(TRIM(name)) ELSE NULL END');

            $table->unique('active_category_name', 'categories_active_category_name_unique');
        });
    }

    public function down(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->dropUnique('categories_active_category_name_unique');
        });

        Schema::table('categories', function (Blueprint $table) {
            $table->dropColumn('active_category_name');
        });

        Schema::table('categories', function (Blueprint $table) {
            $table->dropColumn('is_active');
        });
    }
};

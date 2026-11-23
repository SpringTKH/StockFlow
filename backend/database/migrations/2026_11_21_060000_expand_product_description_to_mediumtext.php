<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->mediumText('description')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('products')->whereRaw('OCTET_LENGTH(description) > 65535')->exists()) {
            throw new RuntimeException('Cannot restore TEXT while a product description exceeds 65535 bytes.');
        }

        Schema::table('products', function (Blueprint $table) {
            $table->text('description')->nullable()->change();
        });
    }
};

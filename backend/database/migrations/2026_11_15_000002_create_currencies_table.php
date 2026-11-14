<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('currencies', function (Blueprint $table) {
            $table->char('currency_code', 3)->primary();
            $table->string('currency_name', 64);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('currencies');
    }
};

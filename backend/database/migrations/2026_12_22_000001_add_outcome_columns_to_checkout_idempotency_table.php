<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('checkout_idempotency', function (Blueprint $table) {
            $table->string('outcome_status', 32)
                ->default('IN_PROGRESS')
                ->after('order_id');
            $table->unsignedSmallInteger('http_status')
                ->nullable()
                ->after('outcome_status');
            $table->json('response_payload')
                ->nullable()
                ->after('http_status');
        });
    }

    public function down(): void
    {
        Schema::table('checkout_idempotency', function (Blueprint $table) {
            $table->dropColumn([
                'response_payload',
                'http_status',
                'outcome_status',
            ]);
        });
    }
};

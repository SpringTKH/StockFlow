<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_address_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')
                ->constrained('orders')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->string('recipient_full_name', 255);
            $table->string('contact_phone_number', 32);
            $table->string('address_line_1', 255);
            $table->string('address_line_2', 255)->nullable();
            $table->string('city_or_town', 150);
            $table->string('state_or_province', 150);
            $table->string('postal_code', 32);
            $table->char('country', 2);

            $table->unique('order_id', 'order_address_snapshots_order_id_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_address_snapshots');
    }
};

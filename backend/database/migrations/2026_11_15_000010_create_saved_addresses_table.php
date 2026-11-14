<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('saved_addresses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')
                ->constrained('users')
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
            $table->boolean('is_default')->default(false);
            $table->unsignedBigInteger('default_user_id')
                ->nullable()
                ->virtualAs('CASE WHEN is_default = TRUE THEN user_id ELSE NULL END');
            $table->timestamps();

            $table->unique('default_user_id', 'saved_addresses_default_user_id_unique');
            $table->index('user_id', 'saved_addresses_user_id_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('saved_addresses');
    }
};

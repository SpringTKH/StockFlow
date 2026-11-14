<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('carts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')
                ->constrained('users')
                ->restrictOnDelete()
                ->restrictOnUpdate();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('active_user_id')
                ->nullable()
                ->virtualAs('CASE WHEN is_active = TRUE THEN user_id ELSE NULL END');
            $table->timestamps();

            $table->unique('active_user_id', 'carts_active_user_id_unique');
            $table->index('user_id', 'carts_user_id_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('carts');
    }
};

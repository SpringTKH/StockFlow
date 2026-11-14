<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_role', function (Blueprint $table) {
            $table->foreignId('user_id')
                ->constrained('users')
                ->restrictOnDelete()
                ->restrictOnUpdate();

            $table->foreignId('role_id')
                ->constrained('roles')
                ->restrictOnDelete()
                ->restrictOnUpdate();

            $table->primary(['user_id', 'role_id']);
            $table->index('role_id', 'user_role_role_id_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_role');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('connector_squad_roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('server_id')->constrained('connector_servers')->cascadeOnDelete();
            // Keep the mapping after unbinding so an explicit rebind can reuse it.
            $table->unsignedBigInteger('squad_id');
            $table->string('role', 100)->nullable();
            $table->boolean('failed')->default(false);
            $table->string('paused_user', 64)->nullable();
            $table->unique(['server_id', 'squad_id']);
            $table->unique(['server_id', 'role']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('connector_squad_roles');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('connector_servers', function (Blueprint $table) {
            $table->id();
            $table->string('driver', 24);
            $table->string('name', 80);
            $table->string('target', 100);
            $table->string('description', 500)->nullable();
            $table->boolean('enabled')->default(false);
            $table->text('credentials');
            $table->json('bindings');
            $table->timestamps();
            $table->unique(['driver', 'target']);
        });

        Schema::create('connector_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('server_id')->constrained('connector_servers')->restrictOnDelete();
            // Keep the record after a SeAT user is deleted until remote cleanup succeeds.
            $table->unsignedBigInteger('user_id')->index();
            $table->string('remote_id', 128);
            $table->text('secret')->nullable();
            $table->json('managed');
            $table->boolean('removing')->default(false);
            $table->boolean('failed')->default(false);
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
            $table->unique(['server_id', 'user_id']);
            $table->unique(['server_id', 'remote_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('connector_links');
        Schema::dropIfExists('connector_servers');
    }
};

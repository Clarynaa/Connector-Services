<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('connector_servers', function (Blueprint $table) {
            $table->boolean('sync_names')->default(false);
        });
        Schema::table('connector_links', function (Blueprint $table) {
            $table->unsignedInteger('mumble_id')->nullable();
            $table->string('name_error', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('connector_links', function (Blueprint $table) {
            $table->dropColumn(['mumble_id', 'name_error']);
        });
        Schema::table('connector_servers', function (Blueprint $table) {
            $table->dropColumn('sync_names');
        });
    }
};

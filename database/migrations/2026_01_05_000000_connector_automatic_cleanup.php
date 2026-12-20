<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    public function up(): void
    {
        Schema::table('connector_cleanups', function (Blueprint $table) {
            $table->boolean('automatic')->default(false);
        });
    }

    public function down(): void
    {
        // A downgrade must never turn a discovered role into a manual approval.
        DB::table('connector_cleanups')->where('automatic', true)->delete();
        Schema::table('connector_cleanups', function (Blueprint $table) {
            $table->dropColumn('automatic');
        });
    }
};

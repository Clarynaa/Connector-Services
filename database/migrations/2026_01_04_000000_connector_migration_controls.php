<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('connector_servers', function (Blueprint $table) {
            $table->json('policy')->nullable();
        });
        Schema::table('connector_links', function (Blueprint $table) {
            $table->json('losses')->nullable();
        });
        Schema::create('connector_cleanups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('server_id')->constrained('connector_servers')->cascadeOnDelete();
            $table->string('member', 128);
            $table->text('name');
            $table->string('role', 128);
            $table->unsignedBigInteger('approved');
            $table->boolean('failed')->default(false);
            $table->unique(['server_id', 'member', 'role']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('connector_cleanups');
        // Doctrine rebuilds parent tables on SQLite, which can invalidate
        // existing links. SQLite 3.35+ can drop these columns in place.
        if (DB::getDriverName() === 'sqlite' && version_compare(DB::connection()->getPdo()
            ->getAttribute(PDO::ATTR_SERVER_VERSION), '3.35', '>=')) {
            DB::statement('ALTER TABLE connector_links DROP COLUMN losses');
            DB::statement('ALTER TABLE connector_servers DROP COLUMN policy');
            return;
        }
        Schema::table('connector_links', fn (Blueprint $table) => $table->dropColumn('losses'));
        Schema::table('connector_servers', fn (Blueprint $table) => $table->dropColumn('policy'));
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('applinks_data') || Schema::hasColumn('applinks_data', 'app_key')) {
            return;
        }

        Schema::table('applinks_data', function (Blueprint $table) {
            $table->string('app_key', 64)->default('default')->index();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('applinks_data') || ! Schema::hasColumn('applinks_data', 'app_key')) {
            return;
        }

        Schema::table('applinks_data', function (Blueprint $table) {
            $table->dropIndex(['app_key']);
            $table->dropColumn('app_key');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('autonomous_bots', function (Blueprint $table): void {
            $table->boolean('raid_active_players')->default(false)->after('raid_inactive_players');
        });
    }

    public function down(): void
    {
        Schema::table('autonomous_bots', function (Blueprint $table): void {
            $table->dropColumn('raid_active_players');
        });
    }
};

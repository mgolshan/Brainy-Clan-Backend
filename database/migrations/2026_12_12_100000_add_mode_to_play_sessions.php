<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `normal` | `warmup` (docs/API.md "Warm-up game"): the short FTUE first game. Existing
     * sessions are normal games.
     */
    public function up(): void
    {
        Schema::table('play_sessions', function (Blueprint $table) {
            $table->string('mode', 16)->default('normal')->after('category_id');
        });
    }

    public function down(): void
    {
        Schema::table('play_sessions', function (Blueprint $table) {
            $table->dropColumn('mode');
        });
    }
};

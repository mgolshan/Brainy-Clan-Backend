<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Data migration (docs/API.md "Family round"): the global setting `family_round.max_players`
     * (6, kept within 2-6). Only inserted when missing (the unique key (key, scope, scope_id) does
     * not catch a null scope_id in MySQL), so a row an admin already created is kept. Reference
     * caches are flushed after migrations (MigrationsEnded listener).
     */
    private const string KEY = 'family_round.max_players';

    public function up(): void
    {
        $exists = DB::table('settings')->where('key', self::KEY)->where('scope', 'global')->whereNull('scope_id')->exists();

        if (! $exists) {
            DB::table('settings')->insert([
                'key' => self::KEY,
                'scope' => 'global',
                'scope_id' => null,
                'value' => json_encode(6),
                'description' => 'Family round ("Pass the tablet"): most players in one round, 2-6.',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('settings')->where('key', self::KEY)->where('scope', 'global')->whereNull('scope_id')->delete();
    }
};

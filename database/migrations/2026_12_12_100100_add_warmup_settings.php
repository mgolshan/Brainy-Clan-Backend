<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Data migration (docs/API.md "Warm-up game"): the global settings of the FTUE warm-up game.
     * Only missing keys are inserted (the unique key (key, scope, scope_id) does not catch a null
     * scope_id in MySQL), so rows an admin already created are kept. Reference caches are flushed
     * after migrations (MigrationsEnded listener).
     */
    private const array WARMUP_SETTINGS = [
        'play.warmup_items' => [2, 'Questions in the warm-up game (the FTUE first game), 1-5.'],
        'play.warmup_max_difficulty' => [2, 'Hardest difficulty of a warm-up question (easiest first).'],
        'play.warmup_categories' => [['science-nature', 'world-geography', 'food-world', 'our-planet'], 'Category slugs tried in order for the warm-up game (the first one the member may play with enough easy multiple-choice items).'],
    ];

    public function up(): void
    {
        $now = now();
        $rows = [];
        $existing = DB::table('settings')->where('scope', 'global')->whereNull('scope_id')
            ->whereIn('key', array_keys(self::WARMUP_SETTINGS))->pluck('key')->all();

        foreach (self::WARMUP_SETTINGS as $key => [$value, $description]) {
            if (in_array($key, $existing, true)) {
                continue;
            }

            $rows[] = [
                'key' => $key,
                'scope' => 'global',
                'scope_id' => null,
                'value' => json_encode($value),
                'description' => $description,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($rows !== []) {
            DB::table('settings')->insert($rows);
        }
    }

    public function down(): void
    {
        DB::table('settings')->whereIn('key', array_keys(self::WARMUP_SETTINGS))->where('scope', 'global')->whereNull('scope_id')->delete();
    }
};

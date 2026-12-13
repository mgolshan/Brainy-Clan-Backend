<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Data migration (docs/API.md "Shared devices and profile PINs"): the global settings
     * `shared_devices.auto_lock_minutes` (5, 1-60) and `shared_devices.profile_token_hours` (12), and
     * the tier setting `shared_devices.max` (free 3, family 3, big_clan 5, classroom 40). Only missing
     * rows are inserted (the unique key (key, scope, scope_id) does not catch a null scope_id in
     * MySQL), so rows an admin already created are kept. Reference caches are flushed after
     * migrations (MigrationsEnded listener).
     */
    private const array GLOBAL_SETTINGS = [
        'shared_devices.auto_lock_minutes' => [5, 'Family devices: minutes without a touch (or in the background) before the app goes back to the "Who\'s playing?" picker, 1-60.'],
        'shared_devices.profile_token_hours' => [12, 'Family devices: hours a profile stays signed in on a shared device before the picker shows again.'],
    ];

    private const array MAX_PER_TIER = [
        'free' => [3, 'Free tier: family devices (shared tablets with the "Who\'s playing?" picker).'],
        'family' => [3, 'Family plan: family devices (shared tablets with the "Who\'s playing?" picker).'],
        'big_clan' => [5, 'Big Clan plan: family devices (shared tablets with the "Who\'s playing?" picker).'],
        'classroom' => [40, 'Classroom plan: class devices (shared tablets with the "Who\'s playing?" picker).'],
    ];

    public function up(): void
    {
        $now = now();
        $rows = [];
        $existing = DB::table('settings')->where('scope', 'global')->whereNull('scope_id')
            ->whereIn('key', array_keys(self::GLOBAL_SETTINGS))->pluck('key')->all();

        foreach (self::GLOBAL_SETTINGS as $key => [$value, $description]) {
            if (! in_array($key, $existing, true)) {
                $rows[] = ['key' => $key, 'scope' => 'global', 'scope_id' => null, 'value' => json_encode($value), 'description' => $description, 'created_at' => $now, 'updated_at' => $now];
            }
        }

        if ($rows !== []) {
            DB::table('settings')->insert($rows);
        }

        $tierRows = [];

        foreach (self::MAX_PER_TIER as $tier => [$value, $description]) {
            $tierRows[] = ['key' => 'shared_devices.max', 'scope' => 'tier', 'scope_id' => $tier, 'value' => json_encode($value), 'description' => $description, 'created_at' => $now, 'updated_at' => $now];
        }

        DB::table('settings')->insertOrIgnore($tierRows);
    }

    public function down(): void
    {
        DB::table('settings')->whereIn('key', array_keys(self::GLOBAL_SETTINGS))->where('scope', 'global')->whereNull('scope_id')->delete();
        DB::table('settings')->where('key', 'shared_devices.max')->where('scope', 'tier')->delete();
    }
};

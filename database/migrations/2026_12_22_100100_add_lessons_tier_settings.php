<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Data migration (docs/API.md "Lessons" → "Policy"): the tier settings `lessons.max_categories`
     * and `lessons.max_lessons_per_category` — free 2 / 3, every paid tier null / null (no limit).
     * Insert-or-ignore on the unique key (key, scope, scope_id), so rows an admin already created
     * are kept. Reference caches are flushed after migrations (MigrationsEnded listener).
     */
    public const array LIMITS = [
        'free' => [2, 3],
        'family' => [null, null],
        'big_clan' => [null, null],
        'classroom' => [null, null],
    ];

    public function up(): void
    {
        $now = now();
        $rows = [];

        foreach (self::LIMITS as $tier => [$categories, $perCategory]) {
            $rows[] = [
                'key' => 'lessons.max_categories',
                'scope' => 'tier',
                'scope_id' => $tier,
                'value' => json_encode($categories),
                'description' => 'Watch & Learn: lesson categories open on this plan, in sort order (null = all).',
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $rows[] = [
                'key' => 'lessons.max_lessons_per_category',
                'scope' => 'tier',
                'scope_id' => $tier,
                'value' => json_encode($perCategory),
                'description' => 'Watch & Learn: lessons open per category on this plan, in sort order (null = all).',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('settings')->insertOrIgnore($rows);
    }

    public function down(): void
    {
        DB::table('settings')->whereIn('key', ['lessons.max_categories', 'lessons.max_lessons_per_category'])->where('scope', 'tier')->delete();
    }
};

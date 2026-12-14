<?php

namespace Database\Factories;

use App\Modules\Family\Models\FamilyMember;
use App\Modules\Play\Models\FamilyRound;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An active family round without players; tests start real rounds through the API (players,
 * sessions and items). Use it for bare rounds (e.g. the hourly job or admin lists).
 *
 * @extends Factory<FamilyRound>
 */
class FamilyRoundFactory extends Factory
{
    protected $model = FamilyRound::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'started_by_member_id' => FamilyMember::factory(),
            'family_id' => fn (array $attributes) => FamilyMember::query()->whereKey($attributes['started_by_member_id'])->value('family_id'),
            'category_id' => null,
            'turns_per_player' => 3,
            'status' => FamilyRound::STATUS_ACTIVE,
            'started_at' => now(),
            'last_activity_at' => now(),
            'completed_at' => null,
        ];
    }

    /**
     * A round started by this member (in their family).
     */
    public function startedBy(FamilyMember $member): static
    {
        return $this->state(fn () => ['family_id' => $member->family_id, 'started_by_member_id' => $member->id]);
    }

    public function completed(): static
    {
        return $this->state(fn () => ['status' => FamilyRound::STATUS_COMPLETED, 'completed_at' => now()]);
    }
}

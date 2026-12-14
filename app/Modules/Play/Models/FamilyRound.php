<?php

namespace App\Modules\Play\Models;

use App\Modules\Content\Models\Category;
use App\Modules\Family\Models\Family;
use App\Modules\Family\Models\FamilyMember;
use Database\Factories\FamilyRoundFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A family round ("Pass the tablet", docs/API.md "Family round"): 2–6 players take turns on one
 * device. Each player has one hidden play session (`mode: family_round`, `round_position` = their
 * place in the turn order); the round items are those sessions' items, played round-robin.
 *
 * @property int $id
 * @property int $family_id
 * @property int $started_by_member_id
 * @property int|null $category_id null = Mix
 * @property int $turns_per_player
 * @property string $status
 * @property Carbon $started_at
 * @property Carbon $last_activity_at the start or the last answer (the hourly job abandons rounds idle for 24 h)
 * @property Carbon|null $completed_at
 * @property-read Family $family
 * @property-read FamilyMember $starter
 * @property-read Collection<int, PlaySession> $sessions
 */
#[Fillable(['family_id', 'started_by_member_id', 'category_id', 'turns_per_player', 'status', 'started_at', 'last_activity_at', 'completed_at'])]
#[UseFactory(FamilyRoundFactory::class)]
class FamilyRound extends Model
{
    /** @use HasFactory<FamilyRoundFactory> */
    use HasFactory;

    public const string STATUS_ACTIVE = 'active';

    public const string STATUS_COMPLETED = 'completed';

    public const string STATUS_ABANDONED = 'abandoned';

    protected function casts(): array
    {
        return [
            'turns_per_player' => 'integer',
            'started_at' => 'datetime',
            'last_activity_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Family, $this>
     */
    public function family(): BelongsTo
    {
        return $this->belongsTo(Family::class);
    }

    /**
     * @return BelongsTo<FamilyMember, $this>
     */
    public function starter(): BelongsTo
    {
        return $this->belongsTo(FamilyMember::class, 'started_by_member_id');
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * The players' sessions in turn order.
     *
     * @return HasMany<PlaySession, $this>
     */
    public function sessions(): HasMany
    {
        return $this->hasMany(PlaySession::class)->orderBy('round_position');
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }
}

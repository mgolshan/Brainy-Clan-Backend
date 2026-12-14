<?php

namespace App\Modules\Play\Models;

use App\Modules\Content\Models\Category;
use App\Modules\Family\Models\FamilyMember;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One sitting: a target, a mistake allowance (blunder cap) and the items served.
 *
 * @property int $id
 * @property int $family_id
 * @property int $member_id
 * @property int $category_id
 * @property string $mode
 * @property int|null $family_round_id family-round sessions: their round
 * @property int|null $round_position family-round sessions: the player's place in the turn order (0-based)
 * @property int $target_points
 * @property int $blunder_cap
 * @property int $mistakes
 * @property int $points
 * @property int $second_chances_used
 * @property bool $redemption_failed
 * @property string $status
 * @property Carbon $started_at
 * @property Carbon|null $completed_at
 * @property-read FamilyMember $member
 * @property-read FamilyRound|null $round
 * @property-read Collection<int, SessionItem> $items
 */
#[Fillable(['family_id', 'member_id', 'category_id', 'mode', 'family_round_id', 'round_position', 'target_points', 'blunder_cap', 'mistakes', 'points', 'second_chances_used', 'redemption_failed', 'status', 'started_at', 'completed_at'])]
class PlaySession extends Model
{
    public const string MODE_NORMAL = 'normal';

    /** The short FTUE first game (docs/API.md "Warm-up game"): completed after its last answer. */
    public const string MODE_WARMUP = 'warmup';

    /**
     * A player's session in a family round (docs/API.md "Family round"): played only through the
     * round, invisible to the normal play endpoints, completed after its last answer.
     */
    public const string MODE_FAMILY_ROUND = 'family_round';

    public const string STATUS_ACTIVE = 'active';

    public const string STATUS_REDEMPTION = 'redemption';

    public const string STATUS_FAILED = 'failed';

    public const string STATUS_COMPLETED = 'completed';

    public const string STATUS_ABANDONED = 'abandoned';

    /** Resumable: the app offers "Continue your game" (`GET /play/sessions/current`). */
    public const array UNFINISHED_STATUSES = [self::STATUS_ACTIVE, self::STATUS_FAILED, self::STATUS_REDEMPTION];

    /** @var array<string, mixed> */
    protected $attributes = [
        'mode' => self::MODE_NORMAL,
    ];

    protected function casts(): array
    {
        return [
            'family_round_id' => 'integer',
            'round_position' => 'integer',
            'target_points' => 'integer',
            'blunder_cap' => 'integer',
            'mistakes' => 'integer',
            'points' => 'integer',
            'second_chances_used' => 'integer',
            'redemption_failed' => 'boolean',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<FamilyMember, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(FamilyMember::class, 'member_id');
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * @return HasMany<SessionItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(SessionItem::class)->orderBy('position');
    }

    /**
     * @return HasMany<SecondChance, $this>
     */
    public function secondChances(): HasMany
    {
        return $this->hasMany(SecondChance::class);
    }

    /**
     * @return BelongsTo<FamilyRound, $this>
     */
    public function round(): BelongsTo
    {
        return $this->belongsTo(FamilyRound::class, 'family_round_id');
    }

    /**
     * Sessions the normal play endpoints see: everything but family-round sessions (those are
     * played through their round only).
     *
     * @param  Builder<PlaySession>  $query
     */
    public function scopeOutsideFamilyRounds(Builder $query): void
    {
        $query->where('mode', '!=', self::MODE_FAMILY_ROUND);
    }

    public function isWarmup(): bool
    {
        return $this->mode === self::MODE_WARMUP;
    }

    public function isFamilyRound(): bool
    {
        return $this->mode === self::MODE_FAMILY_ROUND;
    }

    /**
     * Warm-up and family-round sessions end after their last item, right or wrong, and never fail.
     */
    public function completesAfterLastItem(): bool
    {
        return $this->isWarmup() || $this->isFamilyRound();
    }

    public function isFinished(): bool
    {
        return in_array($this->status, [self::STATUS_COMPLETED, self::STATUS_ABANDONED], true);
    }
}

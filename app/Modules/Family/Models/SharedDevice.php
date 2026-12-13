<?php

namespace App\Modules\Family\Models;

use App\Modules\Identity\Models\Device;
use Database\Factories\SharedDeviceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A device an adult admin turned into a "Family device" (docs/API.md "Shared devices and profile
 * PINs"). The app keeps the device key; only its SHA-256 is stored. Turning it off deletes the row
 * (after revoking the tokens bound to it).
 *
 * @property int $id
 * @property int $family_id
 * @property string $name
 * @property string $platform
 * @property string $key_hash
 * @property int|null $created_by_member_id
 * @property Carbon|null $last_switch_at
 * @property Carbon|null $created_at
 * @property-read Family $family
 * @property-read FamilyMember|null $createdBy
 */
#[Fillable(['family_id', 'name', 'platform', 'key_hash', 'created_by_member_id', 'last_switch_at'])]
#[Hidden(['key_hash'])]
#[UseFactory(SharedDeviceFactory::class)]
class SharedDevice extends Model
{
    /** @use HasFactory<SharedDeviceFactory> */
    use HasFactory;

    public const string KEY_PREFIX = 'sdk_';

    /** Random characters after the prefix. */
    public const int KEY_LENGTH = 64;

    protected function casts(): array
    {
        return [
            'last_switch_at' => 'datetime',
        ];
    }

    /**
     * A new device key (`sdk_` + 64 random URL-safe characters), shown to the app once.
     */
    public static function generateKey(): string
    {
        return self::KEY_PREFIX.Str::random(self::KEY_LENGTH);
    }

    public static function hashKey(string $key): string
    {
        return hash('sha256', $key);
    }

    /**
     * Whether a string has the device key format (checked before any lookup).
     */
    public static function looksLikeKey(string $key): bool
    {
        return preg_match('/^'.self::KEY_PREFIX.'[A-Za-z0-9]{'.self::KEY_LENGTH.'}$/', $key) === 1;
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
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(FamilyMember::class, 'created_by_member_id');
    }

    /**
     * Device rows of the profile tokens bound to this shared device (one member at a time).
     *
     * @return HasMany<Device, $this>
     */
    public function devices(): HasMany
    {
        return $this->hasMany(Device::class);
    }
}

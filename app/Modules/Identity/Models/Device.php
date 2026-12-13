<?php

namespace App\Modules\Identity\Models;

use App\Modules\Family\Models\SharedDevice;
use Database\Factories\DeviceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * One signed-in device, bound to the Sanctum token it uses.
 *
 * @property int $id
 * @property int $user_id
 * @property int|null $personal_access_token_id
 * @property int|null $shared_device_id The shared device this profile token is bound to (docs/API.md "Shared devices and profile PINs")
 * @property string $signed_in_via {@see self::VIA_SIGN_IN} or {@see self::VIA_SWITCH}
 * @property string $name
 * @property string $platform
 * @property string|null $app_version
 * @property string|null $push_token
 * @property Carbon|null $last_seen_at
 * @property Carbon|null $created_at
 * @property-read SharedDevice|null $sharedDevice
 */
#[Fillable(['user_id', 'personal_access_token_id', 'shared_device_id', 'signed_in_via', 'name', 'platform', 'app_version', 'push_token', 'last_seen_at'])]
#[UseFactory(DeviceFactory::class)]
class Device extends Model
{
    /** @use HasFactory<DeviceFactory> */
    use HasFactory;

    public const array PLATFORMS = ['ios', 'android', 'web'];

    /** The token came from a real sign-in (email, social, sign-in code, invite, sign-up). */
    public const string VIA_SIGN_IN = 'sign_in';

    /** The token came from a profile switch on a shared device (picker, PIN). */
    public const string VIA_SWITCH = 'switch';

    /** A token from a real sign-in counts as fresh this long (`PUT /me/pin` without `current_pin`). */
    public const int FRESH_MINUTES = 10;

    /**
     * Matches the column default, so a just-created device has it without a refresh.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'signed_in_via' => self::VIA_SIGN_IN,
    ];

    protected function casts(): array
    {
        return [
            'last_seen_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<PersonalAccessToken, $this>
     */
    public function token(): BelongsTo
    {
        return $this->belongsTo(PersonalAccessToken::class, 'personal_access_token_id');
    }

    /**
     * @return BelongsTo<SharedDevice, $this>
     */
    public function sharedDevice(): BelongsTo
    {
        return $this->belongsTo(SharedDevice::class);
    }
}

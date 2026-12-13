<?php

namespace App\Modules\Family;

use App\Modules\Core\ModuleServiceProvider;
use App\Modules\Family\Support\SharedDeviceKeys;
use App\Modules\Identity\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class FamilyServiceProvider extends ModuleServiceProvider
{
    /** Classroom code cards (docs/API.md "Classroom tools" → "Code cards"): calls per hour per family. */
    public const int CODE_CARDS_PER_HOUR = 10;

    /** Shared device key calls (docs/API.md "Shared devices and profile PINs"): per key and per IP. */
    public const int SHARED_DEVICE_CALLS_PER_MINUTE = 30;

    public function boot(): void
    {
        RateLimiter::for('classroom-codes', function (Request $request) {
            $user = $request->user();
            $familyId = $user instanceof User ? $user->activeMembership()?->family_id : null;

            return Limit::perHour(self::CODE_CARDS_PER_HOUR)->by($familyId !== null ? 'classroom-codes|'.$familyId : 'classroom-codes-ip|'.$request->ip());
        });

        // Calls made with a shared device key: 30/min per key and per IP (the key only as a hash).
        RateLimiter::for('shared-device', function (Request $request) {
            $limits = [Limit::perMinute(self::SHARED_DEVICE_CALLS_PER_MINUTE)->by('shared-device-ip|'.$request->ip())];
            $key = SharedDeviceKeys::throttleKey($request);

            if ($key !== null) {
                $limits[] = Limit::perMinute(self::SHARED_DEVICE_CALLS_PER_MINUTE)->by('shared-device-key|'.$key);
            }

            return $limits;
        });

        parent::boot();
    }
}

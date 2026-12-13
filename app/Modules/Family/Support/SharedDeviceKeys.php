<?php

namespace App\Modules\Family\Support;

use App\Modules\Core\Exceptions\ApiException;
use App\Modules\Family\Models\SharedDevice;
use Illuminate\Http\Request;

/**
 * Finds the shared device of an `X-Shared-Device-Key` header (docs/API.md "Shared devices and
 * profile PINs"). Only the key's SHA-256 is stored and looked up (so the lookup leaks nothing
 * about the key), then compared with `hash_equals`. A malformed, unknown or turned-off key (or one
 * of a deleted family) → 401 `shared_device_invalid`.
 */
class SharedDeviceKeys
{
    public const string HEADER = 'X-Shared-Device-Key';

    /** Request attribute holding the resolved device (`shared-device` middleware). */
    public const string ATTRIBUTE = 'shared_device';

    /**
     * The device of the request's header; null when the header is absent.
     *
     * @throws ApiException
     */
    public function fromRequest(Request $request): ?SharedDevice
    {
        $key = $request->header(self::HEADER);

        if (! is_string($key) || $key === '') {
            return null;
        }

        return $this->find($key) ?? throw ApiException::sharedDeviceInvalid();
    }

    /**
     * The device (with its family) of a key, or null.
     */
    public function find(string $key): ?SharedDevice
    {
        if (! SharedDevice::looksLikeKey($key)) {
            return null;
        }

        $hash = SharedDevice::hashKey($key);

        /** @var SharedDevice|null $device */
        $device = SharedDevice::query()->with('family')->where('key_hash', $hash)->first();

        if ($device === null || ! hash_equals($device->key_hash, $hash) || $device->family->deleted_at !== null) {
            return null;
        }

        return $device;
    }

    /**
     * Throttle key part for a header value (never the raw key).
     */
    public static function throttleKey(Request $request): ?string
    {
        $key = $request->header(self::HEADER);

        return is_string($key) && $key !== '' ? hash('sha256', $key) : null;
    }
}

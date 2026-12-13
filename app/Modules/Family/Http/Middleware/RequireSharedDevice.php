<?php

namespace App\Modules\Family\Http\Middleware;

use App\Modules\Core\Exceptions\ApiException;
use App\Modules\Family\Support\SharedDeviceKeys;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `shared-device` middleware for the calls made with the device key (`GET /shared-device`, switch,
 * setup-pin): 401 `shared_device_invalid` unless `X-Shared-Device-Key` names a shared device. The
 * device (with its family) is put on the request attribute `shared_device`. Runs before the Form
 * Request, so a bad key is a 401 before any 422.
 */
class RequireSharedDevice
{
    public function __construct(private readonly SharedDeviceKeys $keys) {}

    public function handle(Request $request, Closure $next): Response
    {
        $device = $this->keys->fromRequest($request) ?? throw ApiException::sharedDeviceInvalid();

        $request->attributes->set(SharedDeviceKeys::ATTRIBUTE, $device);

        return $next($request);
    }
}

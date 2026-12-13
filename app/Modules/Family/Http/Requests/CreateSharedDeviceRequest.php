<?php

namespace App\Modules\Family\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CreateSharedDeviceRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Shown on the device and in the admin's list, e.g. "Living room tablet". */
            'name' => ['required', 'string', 'min:1', 'max:40'],
            /** The caller's own PIN, to confirm (409 `pin_setup_required` when they have none yet). */
            'current_pin' => ['nullable', 'string', 'max:20'],
        ];
    }
}

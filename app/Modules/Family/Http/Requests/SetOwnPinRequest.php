<?php

namespace App\Modules\Family\Http\Requests;

use App\Modules\Family\Support\ProfilePinRule;
use Illuminate\Foundation\Http\FormRequest;

class SetOwnPinRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** The new PIN: 4–8 digits, not all the same digit, not a straight run (`1234`, `9876`). */
            'pin' => ['required', 'string', new ProfilePinRule, 'confirmed'],
            'pin_confirmation' => ['required', 'string'],
            /** Required when I already have a PIN, unless this token is fresh (a real sign-in less than 10 min ago). */
            'current_pin' => ['nullable', 'string', 'max:20'],
        ];
    }
}

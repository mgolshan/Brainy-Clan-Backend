<?php

namespace App\Modules\Family\Http\Requests;

use App\Modules\Family\Support\ProfilePinRule;
use Illuminate\Foundation\Http\FormRequest;

class SetMemberPinRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** The child's or teen's new PIN: 4–8 digits, not all the same digit, not a straight run. */
            'pin' => ['required', 'string', new ProfilePinRule, 'confirmed'],
            'pin_confirmation' => ['required', 'string'],
        ];
    }
}

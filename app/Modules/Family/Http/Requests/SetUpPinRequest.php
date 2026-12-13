<?php

namespace App\Modules\Family\Http\Requests;

use App\Modules\Family\Support\ProfilePinRule;
use Illuminate\Foundation\Http\FormRequest;

class SetUpPinRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** The student (a `setup` profile whose `setup_with` has `admin_pin`). */
            'member_id' => ['required', 'integer'],
            /** An active adult admin (teacher) with a PIN. */
            'unlock_member_id' => ['required', 'integer'],
            /** That admin's PIN, typed for this setup only. */
            'unlock_pin' => ['required', 'string', 'max:20'],
            /** The student's new PIN: 4–8 digits, not all the same digit, not a straight run. */
            'pin' => ['required', 'string', new ProfilePinRule, 'confirmed'],
            'pin_confirmation' => ['required', 'string'],
        ];
    }
}

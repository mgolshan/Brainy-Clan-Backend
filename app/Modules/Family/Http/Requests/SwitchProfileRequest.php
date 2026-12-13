<?php

namespace App\Modules\Family\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SwitchProfileRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** The picked profile (`profiles[].member_id`). */
            'member_id' => ['required', 'integer'],
            /** The member's PIN, or the unlocking admin's PIN with `unlock_member_id`. Not needed for `open` profiles. */
            'pin' => ['nullable', 'string', 'max:20'],
            /** An active adult admin with a PIN, whose PIN unlocks the profile (only when `admin_pin_unlocks`). */
            'unlock_member_id' => ['nullable', 'integer'],
        ];
    }
}

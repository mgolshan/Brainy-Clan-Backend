<?php

namespace App\Modules\Play\Http\Requests;

/**
 * Same response rules as a play answer, for the round item of the current turn.
 */
class FamilyRoundAnswerRequest extends SubmitAnswerRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = parent::rules();
        unset($rules['session_item_id']);

        return [
            /** The round item of the current turn (`current_turn.round_item_id`). */
            'round_item_id' => ['required', 'integer'],
            ...$rules,
        ];
    }
}

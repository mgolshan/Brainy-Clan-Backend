<?php

namespace App\Modules\Play\Http\Requests;

use App\Modules\Play\Models\PlaySession;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StartSessionRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** `warmup`: the short FTUE first game in a server-picked category (`category_id` is ignored). @default normal */
            'mode' => ['sometimes', 'string', Rule::in([PlaySession::MODE_NORMAL, PlaySession::MODE_WARMUP])],
            'category_id' => $this->isWarmup() ? ['nullable'] : ['required', 'integer', 'exists:categories,id'],
        ];
    }

    public function isWarmup(): bool
    {
        return $this->input('mode') === PlaySession::MODE_WARMUP;
    }
}

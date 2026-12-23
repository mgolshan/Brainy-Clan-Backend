<?php

namespace App\Modules\Lessons\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The approved reference sheet of one recurring lesson persona (ids and descriptions live in
 * database/data/lessons/cast.php, see App\Modules\Lessons\Generation\LessonCast). `sheet_path` is
 * a PNG on the `media` disk; `sheet_meta` records how it was made (model, references, time).
 *
 * @property int $id
 * @property string $persona
 * @property string|null $sheet_path
 * @property array<string, mixed>|null $sheet_meta
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['persona', 'sheet_path', 'sheet_meta'])]
class LessonCastMember extends Model
{
    protected function casts(): array
    {
        return [
            'sheet_meta' => 'array',
        ];
    }
}

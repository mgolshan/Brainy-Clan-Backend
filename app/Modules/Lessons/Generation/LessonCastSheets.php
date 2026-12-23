<?php

namespace App\Modules\Lessons\Generation;

use App\Modules\Lessons\Models\LessonCastMember;
use App\Modules\Lessons\Support\MediaStorage;
use RuntimeException;

/**
 * Draws a persona's reference character sheet with Gemini (front and three-quarter view, plain
 * background, house style) and makes it the approved sheet (LessonCastMember). The family's anchor
 * personas (`ANCHORS`, Mia and Dad) are drawn first; the others get the anchors' sheets as
 * references so the whole family shares one look and skin tone.
 */
class LessonCastSheets
{
    /** @var list<string> personas whose sheets anchor the family's look */
    public const array ANCHORS = ['mia', 'dad'];

    public function __construct(
        private readonly LessonCast $cast,
        private readonly ScriptPrompts $prompts,
        private readonly GeminiClient $gemini,
        private readonly MediaStorage $media,
    ) {}

    /**
     * @param  list<string>|null  $references  reference pictures (bytes); null = the default ones
     * @param  string|null  $note  how the references were chosen (recorded in `sheet_meta`)
     */
    public function generate(string $id, ?array $references = null, ?string $note = null): LessonCastMember
    {
        $this->cast->persona($id);

        if ($references === null) {
            [$references, $note] = $this->defaultReferences($id);
        }

        $generated = $this->gemini->picture($this->prompts->sheetPrompt($id, count($references)), $references);

        if (! str_starts_with($generated['bytes'], "\x89PNG") && ! str_starts_with($generated['bytes'], "\xFF\xD8") && ! str_starts_with($generated['bytes'], 'RIFF')) {
            throw new RuntimeException('Gemini returned an unreadable sheet picture.');
        }

        $extension = match (GeminiClient::imageMime($generated['bytes'])) {
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
            default => 'png',
        };

        $member = LessonCastMember::query()->firstOrNew(['persona' => $id]);
        $previous = $member->sheet_path;
        $member->sheet_path = $this->media->putCast("{$id}-sheet", $generated['bytes'], $extension);
        $member->sheet_meta = [
            'model' => (string) config('lessons.generation.image_model'),
            'prompt_version' => ScriptPrompts::PROMPT_VERSION,
            'references' => $note ?? (count($references).' reference picture(s)'),
            'previous_path' => $previous,
            'usage' => $generated['usage'],
            'generated_at' => now()->toIso8601String(),
        ];
        $member->save();
        $this->cast->refresh();

        return $member;
    }

    /**
     * Anchors get the other anchor's sheet; everyone else gets the anchors' sheets.
     *
     * @return array{0: list<string>, 1: string}
     */
    public function defaultReferences(string $id): array
    {
        $ids = array_values(array_diff(self::ANCHORS, [$id]));
        $references = [];
        $used = [];

        foreach ($ids as $anchor) {
            $sheet = $this->cast->sheet($anchor);

            if ($sheet !== null) {
                $references[] = $sheet;
                $used[] = $anchor;
            }
        }

        return [$references, $used === [] ? 'no references' : 'sheets of '.implode(', ', $used)];
    }
}

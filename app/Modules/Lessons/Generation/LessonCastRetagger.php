<?php

namespace App\Modules\Lessons\Generation;

use App\Modules\Lessons\Models\Lesson;
use Laravel\Ai\Responses\StructuredAgentResponse;
use RuntimeException;
use Throwable;

/**
 * Moves an existing lesson to the recurring cast without rewriting its script: Claude
 * (CastRetagAgent) tags each scene's characters and rewrites its picture prompt with cast tokens;
 * captions, alt texts and questions stay as reviewed. With `allowAdditions`, a family member may be
 * added to a picture where it fits the caption naturally (picture prompt only). Every rewritten
 * prompt must pass ScriptValidator::picturePromptProblems (up to 2 tries with the problems fed
 * back). The old prompts are kept in `generation_meta.cast_retag`.
 */
class LessonCastRetagger
{
    public function __construct(
        private readonly LessonCast $cast,
        private readonly ScriptValidator $validator,
    ) {}

    public function instructions(bool $allowAdditions): string
    {
        $additions = $allowAdditions
            ? 'You MAY add one family member to a picture (for example [leo] brushing his teeth next to [mia], [grandma] in a kindness or baking scene, [mom] in a cooking or gardening scene, [grandpa] on a nature walk) ONLY where it fits the caption naturally and does not change what the caption says or teaches; at most 2 scenes of the lesson get an addition, and pictures that teach a close-up (an animal, an object, a diagram-like view) stay without people. List the added ids in "added".'
            : 'Do NOT add anyone: keep exactly the people of the original prompt ("added" is always []).';

        return <<<TXT
            You edit the picture prompts of an already reviewed children's lesson so that they use the recurring cast of the series. The captions are final and must not change; you only rewrite picture prompts.

            Cast (tokens and who they are):
            {$this->cast->scriptBlock()}

            Rules:
            - Any family member in a picture (the curly-haired girl, her father, mother, little brother, grandparents, "a parent", "her dad", ...) becomes a cast token in square brackets: [mia], [dad], [mom], [leo], [grandma], [grandpa]. The girl of about six to eight is always [mia]. A father is [dad], a mother [mom], a baby or toddler sibling [leo].
            - Remove every description of a cast member's look (hair, skin, age, face, build, beard) and default clothes; the code adds them. Keep a clothing detail only when the scene needs a specific outfit: then use the outfit suffix, e.g. [mia:pajamas], [mia:winter], [dad:winter], [mia:hoodie]. If the original asked for a special detail the outfits do not cover (e.g. reflective strips on a jacket), keep it as a short phrase after the token ("[mia:hoodie] with reflective strips on the sleeves").
            - Never write the words girl, boy, father, mother, dad, mom, parent, brother, sister, grandma, grandpa or family, and never write the names Mia or Leo without brackets.
            - Keep everything else of the prompt: the action, poses, place, objects, light, the camera framing and every "blank/plain" note about objects. Keep it one clear scene. People who are not family (a dentist, a driver, a crossing guard, a friend) stay as generic short descriptions without tokens; never give them a beard (men are clean-shaven).
            - "characters" lists exactly the tokens' ids in the prompt; [] when there is nobody from the family.
            - {$additions}
            - Never mention art style, text, letters, numbers, signs with writing, brands, religion or beards.

            Return the JSON object described by the schema, one entry per scene, in order.
            TXT;
    }

    /**
     * @return array{changed: int, added: array<int, list<string>>, scenes: array<int, array{before: string, after: string, characters: list<string>}>}
     */
    public function retag(Lesson $lesson, bool $allowAdditions = false, bool $save = true): array
    {
        $lesson->loadMissing('scenes');
        $instructions = $this->instructions($allowAdditions);
        $feedback = [];
        $result = null;

        for ($attempt = 1; $attempt <= 2; $attempt++) {
            try {
                $response = (new CastRetagAgent($instructions))->prompt($this->prompt($lesson, $feedback));
            } catch (Throwable $e) {
                throw new RuntimeException('Retag provider error: '.$e->getMessage(), previous: $e);
            }

            $raw = $response instanceof StructuredAgentResponse ? $response->structured : null;
            [$result, $feedback] = $this->check($lesson, is_array($raw) ? $raw : []);

            if ($feedback === []) {
                break;
            }
        }

        if ($feedback !== []) {
            throw new RuntimeException("Retag of [{$lesson->slug}] rejected: ".implode(' ', array_slice($feedback, 0, 6)));
        }

        $report = ['changed' => 0, 'added' => [], 'scenes' => []];
        $history = (array) ($lesson->generation_meta['cast_retag']['before'] ?? []);

        foreach ($lesson->scenes as $scene) {
            $new = $result[$scene->position];
            $report['scenes'][$scene->position] = ['before' => (string) $scene->image_prompt, 'after' => $new['picture_prompt'], 'characters' => $new['characters']];

            if ($new['added'] !== []) {
                $report['added'][$scene->position] = $new['added'];
            }

            if ($new['picture_prompt'] !== $scene->image_prompt || $new['characters'] !== $scene->characters) {
                $report['changed']++;
                $history[$scene->position] ??= (string) $scene->image_prompt;

                if ($save) {
                    $scene->image_prompt = $new['picture_prompt'];
                    $scene->characters = $new['characters'];
                    $scene->save();
                }
            }
        }

        if ($save) {
            $meta = $lesson->generation_meta ?? [];
            $meta['cast_retag'] = [
                'before' => $history,
                'added' => $report['added'],
                'model' => (string) config('lessons.generation.retag_model'),
                'prompt_version' => ScriptPrompts::PROMPT_VERSION,
                'at' => now()->toIso8601String(),
            ];
            $lesson->generation_meta = $meta;
            $lesson->save();
        }

        return $report;
    }

    /**
     * @param  list<string>  $feedback
     */
    private function prompt(Lesson $lesson, array $feedback): string
    {
        $lines = ["Lesson: {$lesson->localizedTitle('en')}", ''];

        foreach ($lesson->scenes as $scene) {
            $lines[] = "Scene {$scene->position}";
            $lines[] = 'Caption (final, do not change): '.($scene->caption['en'] ?? '');
            $lines[] = 'Current picture prompt: '.$scene->image_prompt;
            $lines[] = '';
        }

        if ($feedback !== []) {
            $lines[] = 'Your previous answer was rejected. Fix these problems:';

            foreach ($feedback as $problem) {
                $lines[] = '- '.$problem;
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array{0: array<int, array{picture_prompt: string, characters: list<string>, added: list<string>}>, 1: list<string>}
     */
    private function check(Lesson $lesson, array $raw): array
    {
        $byPosition = [];

        foreach ((array) ($raw['scenes'] ?? []) as $item) {
            if (is_array($item) && is_int($item['position'] ?? null)) {
                $byPosition[$item['position']] = $item;
            }
        }

        $result = [];
        $problems = [];

        foreach ($lesson->scenes as $scene) {
            $item = $byPosition[$scene->position] ?? null;

            if ($item === null || ! is_string($item['picture_prompt'] ?? null) || mb_strlen(trim($item['picture_prompt'])) < 20) {
                $problems[] = "Scene {$scene->position}: missing or too short picture_prompt.";

                continue;
            }

            $prompt = trim((string) preg_replace('/\s+/u', ' ', $item['picture_prompt']));
            $characters = array_values(array_unique(array_filter(array_map(fn ($id) => is_string($id) ? strtolower(trim($id, ' []')) : '', (array) ($item['characters'] ?? [])))));
            $added = array_values(array_filter((array) ($item['added'] ?? []), fn ($id) => is_string($id) && $this->cast->has($id)));

            foreach ($this->validator->picturePromptProblems($prompt, $characters) as $problem) {
                $problems[] = "Scene {$scene->position}: {$problem}.";
            }

            $result[$scene->position] = ['picture_prompt' => $prompt, 'characters' => $characters, 'added' => $added];
        }

        return [$result, $problems];
    }
}

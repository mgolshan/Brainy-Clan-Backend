<?php

namespace App\Modules\Lessons\Generation;

use App\Modules\Lessons\Models\LessonScene;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Promptable;

/**
 * Laravel AI SDK agent that writes one lesson script as structured output: title, summary, scenes
 * (captions, picture prompt, alt text, motion) and 3 multiple-choice questions, in English and
 * Canadian French. Provider and model: config `lessons.generation.script_*`. Tests use
 * `LessonScriptAgent::fake([...])`. ScriptValidator checks the answer.
 */
class LessonScriptAgent implements Agent, HasStructuredOutput
{
    use Promptable;

    public function __construct(private readonly string $systemPrompt) {}

    /** Whether the script provider's API key is set. */
    public static function isConfigured(): bool
    {
        if (self::isFaked()) {
            return true;
        }

        $provider = (string) config('lessons.generation.script_provider', 'anthropic');

        return filled(config("ai.providers.{$provider}.key"));
    }

    public function instructions(): string
    {
        return $this->systemPrompt;
    }

    public function schema(JsonSchema $schema): array
    {
        $pair = fn (string $what) => $schema->object([
            'en' => $schema->string()->description("{$what} in English.")->required(),
            'fr' => $schema->string()->description("{$what} in Canadian French (fr-CA).")->required(),
        ])->required();

        $choices = fn (string $language) => $schema->array()
            ->items($schema->string())
            ->description("Exactly 4 answer choices in {$language}, in the same order in both languages.")
            ->required();

        return [
            'title' => $pair('Lesson title (at most 6 words)'),
            'summary' => $pair('One-sentence summary (at most 12 words)'),
            'scenes' => $schema->array()->items($schema->object([
                'caption' => $pair('What the narrator reads: at most 2 short sentences'),
                'picture_prompt' => $schema->string()->description('English prompt for the image model: one clear everyday scene, no text, no style words; family members only as cast tokens such as [mia] or [dad:winter].')->required(),
                'characters' => $schema->array()->items($schema->string()->enum(app(LessonCast::class)->ids()))->description('Ids of the cast members in the picture ([] when none).')->required(),
                'alt' => $pair('One short sentence describing the picture'),
                'motion' => $schema->string()->enum(LessonScene::MOTIONS)->required(),
            ]))->required(),
            'questions' => $schema->array()->items($schema->object([
                'question' => $pair('The question'),
                'choices_en' => $choices('English'),
                'choices_fr' => $choices('Canadian French'),
                'correct' => $schema->string()->enum(['a', 'b', 'c', 'd'])->description('Letter of the correct choice (a = first).')->required(),
                'explanation' => $pair('Why the answer is right (1-2 short sentences)'),
                'taught_in_scene' => $schema->integer()->description('Number (1-based) of the scene whose caption teaches the answer.')->required(),
            ]))->required(),
        ];
    }

    public function provider(): string
    {
        return (string) config('lessons.generation.script_provider', 'anthropic');
    }

    public function model(): string
    {
        return (string) config('lessons.generation.script_model');
    }

    public function timeout(): int
    {
        return (int) config('lessons.generation.script_timeout', 240);
    }

    public function maxTokens(): int
    {
        return (int) config('lessons.generation.script_max_tokens', 16000);
    }
}

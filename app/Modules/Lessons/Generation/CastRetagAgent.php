<?php

namespace App\Modules\Lessons\Generation;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Promptable;

/**
 * Laravel AI SDK agent that moves an existing lesson's picture prompts to the recurring cast: for
 * each scene it lists the cast members in the picture and rewrites the prompt with cast tokens
 * ([mia], [dad:winter]) instead of free-typed people. Captions are never touched. Model: config
 * `lessons.generation.retag_model`. Tests use `CastRetagAgent::fake([...])`.
 */
class CastRetagAgent implements Agent, HasStructuredOutput
{
    use Promptable;

    public function __construct(private readonly string $systemPrompt) {}

    public function instructions(): string
    {
        return $this->systemPrompt;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'scenes' => $schema->array()->items($schema->object([
                'position' => $schema->integer()->description('The scene number, as given.')->required(),
                'characters' => $schema->array()->items($schema->string()->enum(app(LessonCast::class)->ids()))->description('Ids of the cast members in the picture ([] when none).')->required(),
                'picture_prompt' => $schema->string()->description('The rewritten picture prompt with cast tokens.')->required(),
                'added' => $schema->array()->items($schema->string())->description('Cast ids you ADDED to this scene that were not in the original picture ([] usually).')->required(),
            ]))->required(),
        ];
    }

    public function provider(): string
    {
        return (string) config('lessons.generation.script_provider', 'anthropic');
    }

    public function model(): string
    {
        return (string) config('lessons.generation.retag_model', 'claude-sonnet-5-6');
    }

    public function timeout(): int
    {
        return (int) config('lessons.generation.script_timeout', 240);
    }

    public function maxTokens(): int
    {
        return 8000;
    }
}

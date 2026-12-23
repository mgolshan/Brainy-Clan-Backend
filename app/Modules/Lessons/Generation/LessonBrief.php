<?php

namespace App\Modules\Lessons\Generation;

use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * What one lesson should teach: its slug (matches an existing lesson on rerun), lesson category
 * slug, order inside the category, age range and an English topic description with the key facts.
 * Comes from database/data/lessons/starter.php or the admin "AI lesson generator" form, and is
 * kept in the lesson's `generation_meta.brief` so a run can be resumed.
 */
final readonly class LessonBrief
{
    public function __construct(
        public string $slug,
        public string $category,
        public string $topic,
        public ?int $minAge = null,
        public ?int $maxAge = null,
        public ?int $sort = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data  slug (optional: derived from the topic), category, topic, min_age, max_age, sort
     *
     * @throws ValidationException
     */
    public static function fromArray(array $data): self
    {
        if (blank($data['slug'] ?? null) && filled($data['topic'] ?? null)) {
            $data['slug'] = Str::slug(Str::words((string) $data['topic'], 6, ''));
        }

        /** @var array{slug: string, category: string, topic: string, min_age?: int|null, max_age?: int|null, sort?: int|null} $valid */
        $valid = Validator::make($data, [
            'slug' => ['required', 'string', 'max:96', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/'],
            'category' => ['required', 'string', 'max:64'],
            'topic' => ['required', 'string', 'min:20', 'max:4000'],
            'min_age' => ['nullable', 'integer', 'between:0,120'],
            'max_age' => ['nullable', 'integer', 'between:0,120', 'gte:min_age'],
            'sort' => ['nullable', 'integer', 'between:0,100000'],
        ])->validate();

        return new self(
            slug: $valid['slug'],
            category: $valid['category'],
            topic: trim($valid['topic']),
            minAge: isset($valid['min_age']) ? (int) $valid['min_age'] : null,
            maxAge: isset($valid['max_age']) ? (int) $valid['max_age'] : null,
            sort: isset($valid['sort']) ? (int) $valid['sort'] : null,
        );
    }

    /**
     * @return array{slug: string, category: string, topic: string, min_age: int|null, max_age: int|null, sort: int|null}
     */
    public function toArray(): array
    {
        return [
            'slug' => $this->slug,
            'category' => $this->category,
            'topic' => $this->topic,
            'min_age' => $this->minAge,
            'max_age' => $this->maxAge,
            'sort' => $this->sort,
        ];
    }

    /** "5–12", "5 and up", "up to 10" or "all ages" for the prompt. */
    public function ageLabel(): string
    {
        return match (true) {
            $this->minAge !== null && $this->maxAge !== null => "{$this->minAge}–{$this->maxAge}",
            $this->minAge !== null => "{$this->minAge} and up (children, teens and adults)",
            $this->maxAge !== null => "up to {$this->maxAge}",
            default => 'all ages (children, teens and adults together)',
        };
    }
}

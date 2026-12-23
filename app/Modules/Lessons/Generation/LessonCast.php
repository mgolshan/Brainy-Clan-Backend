<?php

namespace App\Modules\Lessons\Generation;

use App\Modules\Lessons\Models\LessonCastMember;
use App\Modules\Lessons\Support\MediaStorage;
use Illuminate\Support\Collection;
use RuntimeException;
use Throwable;

/**
 * The recurring lesson cast (database/data/lessons/cast.php, config `lessons.generation.cast_file`):
 * one family whose looks never change between pictures. Picture prompts mention a family member
 * only as a token: `[mia]`, or `[mia:pajamas]` for one of the persona's alternate outfits. The code
 * (never the script model) turns the tokens into names and adds each persona's precise description
 * and its approved reference sheet (LessonCastMember) to the picture request.
 */
class LessonCast
{
    /** `[id]` or `[id:outfit]` in a picture prompt. */
    public const string TOKEN = '/\[([a-z_]+)(?::([a-z_]+))?\]/';

    /** @var array<string, mixed>|null */
    private ?array $data = null;

    /** @var Collection<string, LessonCastMember>|null */
    private ?Collection $members = null;

    /**
     * @param  array<string, mixed>|null  $data  the cast file's content (tests); null reads the file
     */
    public function __construct(?array $data = null)
    {
        $this->data = $data;
    }

    /**
     * @return array<string, array{name: array{en: string, fr: string}, role: array{en: string, fr: string}, age: int, look: string, outfits: array<string, string>, personality: string}>
     */
    public function personas(): array
    {
        return (array) ($this->data()['personas'] ?? []);
    }

    /**
     * @return list<string>
     */
    public function ids(): array
    {
        return array_keys($this->personas());
    }

    public function has(string $id): bool
    {
        return isset($this->personas()[$id]);
    }

    /**
     * @return array{name: array{en: string, fr: string}, role: array{en: string, fr: string}, age: int, look: string, outfits: array<string, string>, personality: string}
     */
    public function persona(string $id): array
    {
        $persona = $this->personas()[$id] ?? null;

        if ($persona === null) {
            throw new RuntimeException("Unknown cast member [{$id}].");
        }

        return $persona;
    }

    public function name(string $id, string $locale = 'en'): string
    {
        $name = $this->persona($id)['name'];

        return (string) ($name[$locale] ?? $name['en']);
    }

    public function familyNote(): string
    {
        return (string) ($this->data()['family_note'] ?? '');
    }

    /**
     * @return array<string, string>
     */
    public function extras(): array
    {
        return (array) ($this->data()['extras'] ?? []);
    }

    /**
     * The tokens of a picture prompt, in order of first appearance.
     *
     * @return list<array{token: string, id: string, outfit: string|null}>
     */
    public function tokens(string $prompt): array
    {
        preg_match_all(self::TOKEN, $prompt, $matches, PREG_SET_ORDER);
        $tokens = [];

        foreach ($matches as $match) {
            $tokens[$match[0]] = ['token' => $match[0], 'id' => $match[1], 'outfit' => ($match[2] ?? '') !== '' ? $match[2] : null];
        }

        return array_values($tokens);
    }

    /**
     * Problems of a picture prompt's tokens against the scene's `characters` list (unknown ids or
     * outfits, a token missing from the list, a listed character not in the prompt).
     *
     * @param  list<string>  $characters
     * @return list<string>
     */
    public function tokenProblems(string $prompt, array $characters): array
    {
        $problems = [];
        $used = [];

        foreach ($this->tokens($prompt) as $token) {
            if (! $this->has($token['id'])) {
                $problems[] = "unknown cast id {$token['token']} (cast ids: ".implode(', ', $this->ids()).')';

                continue;
            }

            $used[] = $token['id'];

            if ($token['outfit'] !== null && ! isset($this->persona($token['id'])['outfits'][$token['outfit']])) {
                $problems[] = "unknown outfit {$token['token']} (outfits of {$token['id']}: ".implode(', ', array_keys($this->persona($token['id'])['outfits'])).')';
            }
        }

        foreach (array_diff($used, $characters) as $id) {
            $problems[] = "[{$id}] is in the picture prompt but not in characters";
        }

        foreach (array_diff($characters, $used) as $id) {
            $problems[] = "\"{$id}\" is in characters but the picture prompt never mentions [{$id}]";
        }

        return array_values(array_unique($problems));
    }

    /**
     * The scene prompt with every token replaced by the persona's name ("Mia", "Dad").
     */
    public function expand(string $prompt): string
    {
        return (string) preg_replace_callback(self::TOKEN, fn (array $m) => $this->has($m[1]) ? $this->name($m[1]) : $m[0], $prompt);
    }

    /**
     * The character descriptions for a picture request: one line per cast member in the scene
     * (look and outfit), in the order given.
     *
     * @param  list<string>  $characters
     */
    public function describe(array $characters, string $prompt = ''): string
    {
        $outfits = [];

        foreach ($this->tokens($prompt) as $token) {
            if ($token['outfit'] !== null) {
                $outfits[$token['id']] = $token['outfit'];
            }
        }

        $lines = [];

        foreach ($characters as $id) {
            if (! $this->has($id)) {
                continue;
            }

            $persona = $this->persona($id);
            $outfit = $persona['outfits'][$outfits[$id] ?? 'default'] ?? $persona['outfits']['default'];
            $lines[] = "- {$persona['name']['en']} ({$persona['role']['en']}): {$persona['look']}; wearing {$outfit}.";
        }

        return implode("\n", $lines);
    }

    /**
     * The cast as the script model sees it (ids, who they are, outfits), for the instructions.
     */
    public function scriptBlock(): string
    {
        $lines = [];

        foreach ($this->personas() as $id => $persona) {
            $lines[] = "- [{$id}] {$persona['name']['en']}: {$persona['role']['en']}, about {$persona['age']}; {$persona['personality']}. Outfits: ".implode(', ', array_keys($persona['outfits'])).' (default is used when none is given).';
        }

        return implode("\n", $lines);
    }

    public function member(string $id): ?LessonCastMember
    {
        $this->members ??= LessonCastMember::query()->get()->keyBy('persona');

        return $this->members->get($id);
    }

    /** Forget the cached sheet rows (after a sheet changed). */
    public function refresh(): void
    {
        $this->members = null;
    }

    /**
     * The persona's approved reference sheet (PNG bytes), or null when it has none yet.
     */
    public function sheet(string $id): ?string
    {
        $path = $this->member($id)?->sheet_path;

        if (blank($path)) {
            return null;
        }

        try {
            $disk = app(MediaStorage::class)->disk();

            return $disk->exists($path) ? (string) $disk->get($path) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function data(): array
    {
        if ($this->data === null) {
            $file = (string) config('lessons.generation.cast_file', database_path('data/lessons/cast.php'));
            $data = is_file($file) ? require $file : [];
            $this->data = is_array($data) ? $data : [];
        }

        return $this->data;
    }
}

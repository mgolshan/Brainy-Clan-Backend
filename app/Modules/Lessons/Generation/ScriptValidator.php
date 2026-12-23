<?php

namespace App\Modules\Lessons\Generation;

use App\Modules\Lessons\Models\LessonScene;

/**
 * Checks a model-written lesson script (schema, structure, length and content rules) and returns
 * it normalized, or the list of problems (sent back to the model on the next attempt, and shown to
 * the admin when every attempt failed). The content checks are a safety net for obvious slips; an
 * editor still reviews every lesson before it is published.
 *
 * Normalized script:
 * {title: {en, fr}, summary: {en, fr},
 *  scenes: [{caption: {en, fr}, alt: {en, fr}, picture_prompt, characters: [cast ids], motion}],
 *  questions: [{question: {en, fr}, choices: {en: [4], fr: [4]}, correct: a-d, explanation: {en, fr}, taught_in_scene}]}
 */
class ScriptValidator
{
    public const int QUESTION_COUNT = 3;

    public const int CHOICE_COUNT = 4;

    public const array LETTERS = ['a', 'b', 'c', 'd'];

    /**
     * Words and patterns that never belong in a lesson (owner's content rules, brands, wrong
     * emergency numbers, French inclusive writing). Matched case-insensitively on every text.
     *
     * @var array<string, string> regex => reason
     */
    private const array BANNED = [
        '/\b(lgbt\w*|transgender\w*|transsexual\w*|non-?binary|queer\w*|gay|gays|lesbian\w*|bisexual\w*|gender identity|pronouns?|drag queen\w*|woke)\b/iu' => 'LGBTQ+ / gender-identity / "woke" topic',
        '/\b(transgenre\w*|non-binaire\w*|lesbienne\w*|bisexuel\w*|identité de genre|iel|iels|celleux|toustes)\b/iu' => 'LGBTQ+ / gender-identity topic or inclusive pronoun (fr)',
        '/\b(sex|sexy|sexual\w*|sexuel\w*|sexuelle\w*|nude|naked)\b/iu' => 'sexual content',
        '/\b(politic\w*|politique\w*|election\w*|élection\w*|democrat\w*|republican\w*|parliament\w*|parlement\w*|government\w*|gouvernement\w*|president\w*|président\w*|prime minister|premier ministre|protest\w*|manifest(?:ation|ant)\w*|activis\w*|militant\w*|propaganda|propagande)\b/iu' => 'politics or activism',
        '/\b(religio\w*|church\w*|église\w*|mosque\w*|mosquée\w*|synagogue\w*|bible|coran|quran|koran|christmas|noël|easter|pâques|ramadan|hanukkah|diwali)\b/iu' => 'religion or religious holiday',
        '/\b(colgate|crest|oral-?b|sensodyne|coca-?cola|pepsi|mcdonald\w*|nike|adidas|lego|disney|nintendo|playstation|xbox|iphone|ipad|youtube|tiktok|instagram|facebook|netflix|walmart|amazon prime|canada post|postes canada|usps)\b/iu' => 'brand or company name',
        '/\b(?:call|dial|phone|appelle\w*|appeler|compose\w*|composer)\b[^.!?\d]{0,20}\b(?!911\b)\d{2,4}\b/iu' => 'emergency number other than 911',
    ];

    /** @var array<string, string> French-only patterns => reason */
    private const array BANNED_FR = [
        '/\p{L}[·•]\p{L}/u' => 'inclusive writing (·)',
        '/\p{L}\((?:e|es|ne|nes|le|les|rice|rices|euse|euses|ve|ves)\)/u' => 'inclusive writing "(e)"',
        '/\p{Ll}{2,}\.(?:e|es|ne|nes|rice|rices)(?:\.s)?\b/u' => 'inclusive writing ".e."',
        '/(?<![\p{L}-])vous\b/iu' => 'the learner is addressed with "vous" (use "tu")',
        '/(?<![\p{L}-])(?!(?:chez|assez|nez|rez)\b)\p{L}{2,}ez\b/iu' => 'a "vous" verb form (use the "tu" form, e.g. "trouve", not "trouvez")',
    ];

    /**
     * Picture and people rules (docs/PLAN.md "Picture and people rules", Moe 2026-12-23), checked
     * on the picture prompts and the English alt texts: religious / cult / ideological content,
     * religious head coverings, ethnic or traditional costumes, big beards, aggressive faces,
     * sexuality symbols and mixed-ethnicity families. "Cross" is allowed when crossing something
     * (cross the street, crosswalk, cross-legged); "praying mantis" is an insect.
     *
     * @var array<string, string> regex => reason
     */
    private const array PICTURE_BANNED = [
        '/\b(gods?|goddess\w*|deity|deities|jesus|christ|buddha\w*|allah|holy|sacred|spiritual\w*|worship\w*|(?:pray|prays|prayed|praying|prayers?)\b(?!\s+mantis)|temples?|shrines?|chapels?|cathedral\w*|monaster\w*|crucifix\w*|rosar(?:y|ies)|monks?|nuns?|priests?|imams?|rabbis?|pastors?|halos?|angels?|cults?|occult\w*|pentagrams?|star of david|menorah\w*|minarets?|crescent moon and star|(?<!\bto |\byou |\bwe |\bthey |\bthen |\bcan |\band |\bnot |\bnever |\balways |\bbefore )(?:cross|crosses)\b(?!\s*[-.,!?]|\s*$|\s+(?:the|a|an|at|over|safely|carefully|slowly|together|with|while|when|where|here|there|now|road|roads|street|streets|bridge|river|to|from|into)\b))\b/iu' => 'religious, cult or ideological content (pictures show none)',
        '/\b(hijabs?|niqabs?|burqas?|burkas?|chadors?|veils?|veiled|headscar(?:f|ves)|head ?scar(?:f|ves)|turbans?|kippahs?|yarmulkes?|keffiyeh\w*|habit and veil)\b/iu' => 'religious or cultural head covering (only weather or safety gear such as winter hats and bike helmets)',
        '/\b(ethnic|tribal|traditional (?:dress|dresses|clothes|clothing|costumes?|outfits?|robes?|garments?|attire)|national costumes?|folk costumes?|saris?|kimonos?|dashikis?|kaftans?|caftans?|thobes?|dishdashas?)\b/iu' => 'ethnic or traditional clothing (people wear ordinary modern clothes)',
        '/\b(aggressive\w*|furious|menacing|snarl\w*|scowl\w*)\b/iu' => 'aggressive face (friendly, natural expressions)',
        '/\b(pride (?:flags?|parades?|marches?)|rainbow flags?|same-sex|couple kissing)\b/iu' => 'sexuality or LGBTQ+ symbol',
        '/\b(mixed-?race|interracial|biracial|multiracial)\b/iu' => 'mixed-ethnicity family (one family shares the same ethnicity and skin tone)',
    ];

    /**
     * Family words: a family member is always a cast token ([mia], [dad], ...), never described in
     * words, so the code can add the persona's exact look and reference sheet.
     */
    private const string FAMILY_WORDS = '/\b(fathers?|dads?|daddy|mothers?|moms?|mommy|mums?|mummy|parents?|grandmas?|grandmothers?|grandpas?|grandfathers?|grann(?:y|ies)|grandparents?|brothers?|sisters?|siblings?|daughters?|sons|family|families)\b/iu';

    /** A cast member's name typed without its token brackets. */
    private const string BARE_CAST_NAMES = '/(?<!\[)\b(mia|leo)\b(?![:\]])/iu';

    /** Free-typed look of the series heroine (curly-haired girl) instead of the [mia] token. */
    private const string HEROINE_LOOK = '/\bgirl\b[^.]{0,60}\bcurly\b|\bcurly\b[^.]{0,40}\bgirl\b/iu';

    /** Facial hair (men are always clean-shaven); allowed only negated ("no beard", "clean-shaven"). */
    private const string FACIAL_HAIR = '/\b(beards?|bearded|stubble|stubbly|moustaches?|mustaches?|goatees?|sideburns)\b/iu';

    /** Picture prompts that ask for writing in the picture. */
    private const string PICTURE_TEXT = '/(["“”«»]|\b(says|saying|written|writing|labell?ed|labels?|captions?|logos?|brand\w*|letters? [A-Z]\b|numbers? \d|digits?)\b)/u';

    public function __construct(private readonly LessonCast $cast = new LessonCast) {}

    /**
     * Cast and people problems of one picture prompt: unknown or unlisted cast tokens, family
     * members described in words instead of tokens, facial hair.
     *
     * @param  list<string>  $characters
     * @return list<string>
     */
    public function castProblems(string $prompt, array $characters): array
    {
        $problems = $this->cast->tokenProblems($prompt, $characters);
        $plain = (string) preg_replace(LessonCast::TOKEN, ' ', $prompt);

        if (preg_match(self::FAMILY_WORDS, $plain, $match) === 1) {
            $problems[] = "describes a family member in words (\"{$match[0]}\"); family members are always cast tokens such as [dad] or [grandma]";
        }

        if (preg_match(self::BARE_CAST_NAMES, $plain, $match) === 1) {
            $problems[] = "names a cast member without its token (\"{$match[0]}\"); write [".strtolower($match[0]).']';
        }

        if (preg_match(self::HEROINE_LOOK, $plain, $match) === 1) {
            $problems[] = "describes the heroine's look (\"{$match[0]}\"); write [mia] and let the code add her look";
        }

        if (preg_match_all(self::FACIAL_HAIR, $plain, $matches, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($matches[0] as [$word, $offset]) {
                $before = mb_strtolower(substr($plain, max(0, $offset - 40), min(40, $offset)));

                if (preg_match('/\b(no|without|clean-shaven|clean shaven)\b[^.]*$/u', $before) !== 1) {
                    $problems[] = "mentions facial hair (\"{$word}\"); men are always clean-shaven";

                    break;
                }
            }
        }

        return $problems;
    }

    /**
     * Every rule a picture prompt must meet on its own (the picture and people rules, no text in
     * the picture, the banned words, the cast rules), e.g. for a prompt rewritten outside a script.
     *
     * @param  list<string>  $characters
     * @return list<string>
     */
    public function picturePromptProblems(string $prompt, array $characters): array
    {
        $problems = $this->castProblems($prompt, $characters);

        if (preg_match(self::PICTURE_TEXT, $prompt, $match) === 1) {
            $problems[] = "asks for writing in the picture (\"{$match[0]}\")";
        }

        foreach ([...self::BANNED, ...self::PICTURE_BANNED] as $pattern => $reason) {
            if (preg_match($pattern, $prompt, $match) === 1) {
                $problems[] = "not allowed - {$reason} (\"{$match[0]}\")";
            }
        }

        return $problems;
    }

    /**
     * @return array{script: array<string, mixed>|null, errors: list<string>}
     */
    public function validate(mixed $raw, int $minScenes, int $maxScenes): array
    {
        $errors = [];

        if (! is_array($raw)) {
            return ['script' => null, 'errors' => ['The answer is not a JSON object.']];
        }

        $title = $this->pair($raw['title'] ?? null, 'title', $errors, 80);
        $summary = $this->pair($raw['summary'] ?? null, 'summary', $errors, 200);
        $scenes = $this->scenes($raw['scenes'] ?? null, $minScenes, $maxScenes, $errors);
        $questions = $this->questions($raw['questions'] ?? null, count($scenes), $errors);

        $script = [
            'title' => $title,
            'summary' => $summary,
            'scenes' => $scenes,
            'questions' => $questions,
        ];

        if ($errors === []) {
            $errors = $this->contentErrors($script);

            foreach ($scenes as $index => $scene) {
                foreach ($this->castProblems($scene['picture_prompt'], $scene['characters']) as $problem) {
                    $errors[] = 'Scene '.($index + 1)." picture_prompt: {$problem}.";
                }
            }
        }

        return ['script' => $errors === [] ? $script : null, 'errors' => array_values(array_unique($errors))];
    }

    /**
     * Estimated narration seconds per locale (word count / speaking rate, plus the scene pauses),
     * used before the narration exists to ask for a shorter or longer script cheaply.
     *
     * @param  array<string, mixed>  $script
     * @return array{en: float, fr: float}
     */
    public function estimatedSeconds(array $script): array
    {
        $rates = (array) config('lessons.generation.words_per_second', ['en' => 2.4, 'fr' => 2.5]);
        $pause = LessonScene::NARRATION_PAUSE_MS / 1000;
        $result = [];

        foreach (['en', 'fr'] as $locale) {
            $words = 0;

            foreach ($script['scenes'] as $scene) {
                $words += self::wordCount((string) $scene['caption'][$locale]);
            }

            $rate = max(0.5, (float) ($rates[$locale] ?? 2.4));
            $result[$locale] = round($words / $rate + $pause * count($script['scenes']), 1);
        }

        return $result;
    }

    public static function wordCount(string $text): int
    {
        return count(preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }

    public static function sentenceCount(string $text): int
    {
        $text = trim($text);

        if ($text === '') {
            return 0;
        }

        // A sentence ends with . ! ? (or …) followed by a space and an upper-case letter, or the end.
        return count(preg_split('/(?<=[.!?…])\s*["»”]?\s+(?=["«“]?\s*\p{Lu})/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }

    /**
     * @param  list<string>  $errors
     * @return array{en: string, fr: string}
     */
    private function pair(mixed $value, string $field, array &$errors, int $maxLength): array
    {
        $result = ['en' => '', 'fr' => ''];

        foreach (['en', 'fr'] as $locale) {
            $text = is_array($value) && is_string($value[$locale] ?? null) ? trim((string) preg_replace('/\s+/u', ' ', $value[$locale])) : '';

            if ($text === '') {
                $errors[] = "{$field}.{$locale} is missing or empty.";
            } elseif (mb_strlen($text) > $maxLength) {
                $errors[] = "{$field}.{$locale} is too long (".mb_strlen($text)." characters, at most {$maxLength}).";
            }

            $result[$locale] = $text;
        }

        return $result;
    }

    /**
     * @param  list<string>  $errors
     * @return list<array{caption: array{en: string, fr: string}, alt: array{en: string, fr: string}, picture_prompt: string, characters: list<string>, motion: string}>
     */
    private function scenes(mixed $value, int $min, int $max, array &$errors): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            $errors[] = 'scenes must be a list.';

            return [];
        }

        if (count($value) < $min || count($value) > $max) {
            $errors[] = "Write {$min} to {$max} scenes (got ".count($value).').';
        }

        $scenes = [];

        foreach ($value as $index => $scene) {
            $number = $index + 1;

            if (! is_array($scene)) {
                $errors[] = "Scene {$number} is not an object.";

                continue;
            }

            $caption = $this->pair($scene['caption'] ?? null, "scene {$number} caption", $errors, 260);

            foreach (['en', 'fr'] as $locale) {
                if (self::sentenceCount($caption[$locale]) > 2) {
                    $errors[] = "Scene {$number} caption ({$locale}) has more than 2 sentences.";
                }
            }

            $alt = $this->pair($scene['alt'] ?? null, "scene {$number} alt", $errors, 200);
            $prompt = is_string($scene['picture_prompt'] ?? null) ? trim($scene['picture_prompt']) : '';

            if (mb_strlen($prompt) < 20) {
                $errors[] = "Scene {$number} picture_prompt is missing or too short.";
            } elseif (preg_match(self::PICTURE_TEXT, $prompt, $match) === 1) {
                $errors[] = "Scene {$number} picture_prompt asks for writing in the picture (\"{$match[0]}\"); pictures must contain no text, quotes, labels or numbers.";
            }

            $characters = is_array($scene['characters'] ?? null) ? array_values(array_unique(array_filter(array_map(fn ($id) => is_string($id) ? strtolower(trim($id, " []\t")) : '', $scene['characters'])))) : [];

            $motion = is_string($scene['motion'] ?? null) && in_array($scene['motion'], LessonScene::MOTIONS, true) ? $scene['motion'] : 'still';

            $scenes[] = ['caption' => $caption, 'alt' => $alt, 'picture_prompt' => $prompt, 'characters' => $characters, 'motion' => $motion];
        }

        return $scenes;
    }

    /**
     * @param  list<string>  $errors
     * @return list<array{question: array{en: string, fr: string}, choices: array{en: list<string>, fr: list<string>}, correct: string, explanation: array{en: string, fr: string}, taught_in_scene: int}>
     */
    private function questions(mixed $value, int $sceneCount, array &$errors): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            $errors[] = 'questions must be a list.';

            return [];
        }

        if (count($value) !== self::QUESTION_COUNT) {
            $errors[] = 'Write exactly '.self::QUESTION_COUNT.' questions (got '.count($value).').';
        }

        $questions = [];

        foreach ($value as $index => $question) {
            $number = $index + 1;

            if (! is_array($question)) {
                $errors[] = "Question {$number} is not an object.";

                continue;
            }

            $text = $this->pair($question['question'] ?? null, "question {$number}", $errors, 200);
            $explanation = $this->pair($question['explanation'] ?? null, "question {$number} explanation", $errors, 300);
            $choices = [];

            foreach (['en', 'fr'] as $locale) {
                $list = $question["choices_{$locale}"] ?? null;
                $list = is_array($list) ? array_values(array_map(fn ($choice) => is_string($choice) ? trim($choice) : '', $list)) : [];

                if (count($list) !== self::CHOICE_COUNT || in_array('', $list, true)) {
                    $errors[] = "Question {$number} needs exactly ".self::CHOICE_COUNT." non-empty choices in {$locale}.";
                } elseif (count(array_unique(array_map('mb_strtolower', $list))) !== self::CHOICE_COUNT) {
                    $errors[] = "Question {$number} has duplicate choices in {$locale}.";
                }

                foreach ($list as $choice) {
                    if (mb_strlen($choice) > 120) {
                        $errors[] = "Question {$number} has a choice longer than 120 characters ({$locale}).";
                    }
                }

                $choices[$locale] = $list;
            }

            $correct = is_string($question['correct'] ?? null) ? strtolower(trim($question['correct'])) : '';

            if (! in_array($correct, self::LETTERS, true)) {
                $errors[] = "Question {$number}: correct must be one of a, b, c, d.";
            }

            $scene = $question['taught_in_scene'] ?? null;

            if (! is_int($scene) || $scene < 1 || $scene > $sceneCount) {
                $errors[] = "Question {$number}: taught_in_scene must be the number of a scene (1-{$sceneCount}).";
            }

            $questions[] = [
                'question' => $text,
                'choices' => $choices,
                'correct' => $correct,
                'explanation' => $explanation,
                'taught_in_scene' => is_int($scene) ? $scene : 0,
            ];
        }

        return $questions;
    }

    /**
     * @param  array<string, mixed>  $script
     * @return list<string>
     */
    private function contentErrors(array $script): array
    {
        $errors = [];

        foreach ($this->texts($script) as [$where, $locale, $text]) {
            foreach (self::BANNED as $pattern => $reason) {
                if (preg_match($pattern, $text, $match) === 1) {
                    $errors[] = "{$where} ({$locale}): not allowed - {$reason} (\"{$match[0]}\").";
                }
            }

            if (str_ends_with($where, 'picture_prompt') || ($locale === 'en' && str_ends_with($where, ' alt'))) {
                foreach (self::PICTURE_BANNED as $pattern => $reason) {
                    if (preg_match($pattern, $text, $match) === 1) {
                        $errors[] = "{$where}: not allowed - {$reason} (\"{$match[0]}\").";
                    }
                }
            }

            if ($locale === 'fr') {
                foreach (self::BANNED_FR as $pattern => $reason) {
                    if (preg_match($pattern, $text, $match) === 1) {
                        $errors[] = "{$where} (fr): {$reason} (\"{$match[0]}\").";
                    }
                }
            }

            if (preg_match('/https?:\/\/|www\./iu', $text) === 1) {
                $errors[] = "{$where} ({$locale}): no links.";
            }

            if (preg_match('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $text) === 1) {
                $errors[] = "{$where} ({$locale}): no emojis.";
            }
        }

        return $errors;
    }

    /**
     * Every learner-facing text of the script, plus the picture prompts.
     *
     * @param  array<string, mixed>  $script
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private function texts(array $script): array
    {
        $texts = [];

        foreach (['en', 'fr'] as $locale) {
            $texts[] = ['title', $locale, $script['title'][$locale]];
            $texts[] = ['summary', $locale, $script['summary'][$locale]];

            foreach ($script['scenes'] as $index => $scene) {
                $texts[] = ['scene '.($index + 1).' caption', $locale, $scene['caption'][$locale]];
                $texts[] = ['scene '.($index + 1).' alt', $locale, $scene['alt'][$locale]];
            }

            foreach ($script['questions'] as $index => $question) {
                $texts[] = ['question '.($index + 1), $locale, $question['question'][$locale]];
                $texts[] = ['question '.($index + 1).' explanation', $locale, $question['explanation'][$locale]];

                foreach ($question['choices'][$locale] as $choice) {
                    $texts[] = ['question '.($index + 1).' choice', $locale, $choice];
                }
            }
        }

        foreach ($script['scenes'] as $index => $scene) {
            $texts[] = ['scene '.($index + 1).' picture_prompt', 'en', $scene['picture_prompt']];
        }

        return $texts;
    }
}

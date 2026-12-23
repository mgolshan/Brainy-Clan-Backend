<?php

namespace App\Modules\Lessons\Generation;

/**
 * Prompts of the lesson generator: the script instructions for Claude (content rules, stable so they
 * can be cached), the per-lesson prompt built from a brief, and the house style appended to every
 * picture prompt. Bump PROMPT_VERSION when a prompt changes; it is recorded in `generation_meta`.
 */
class ScriptPrompts
{
    public function __construct(private readonly LessonCast $cast = new LessonCast) {}

    public const string PROMPT_VERSION = 'lessons-2026-12-23.3';

    /** The owner's content rules, verbatim. */
    public const string OWNER_RULES = 'No woke culture, No hate, No brain washing, No political or cultural bias, No misinformation, No sexual contents, No trangender or LGBTQ+ related contents';

    /** Appended to every picture prompt so all lessons share one look. */
    public const string HOUSE_STYLE = <<<'TXT'
        Art style: friendly flat cartoon illustration for a children's learning app. Soft, warm pastel colours, simple rounded shapes, clean smooth outlines, gentle even lighting, a calm uncluttered background, ordinary everyday setting. Wide 16:9 landscape picture, main subject clearly visible near the centre.
        Strict rules: absolutely no text of any kind - no letters, no words, no numbers, no digits, no captions, no labels, no signs with writing, no speech bubbles, no logos, no brands, no watermarks; books, screens, signs, packages, clocks and envelopes are blank. No real or famous people. Cartoon people have friendly simple faces, natural poses and hands with five fingers. Nothing scary, violent, gory, dangerous-looking or sad; nothing sexual.
        People and clothes: people look natural and wear ordinary modern casual clothes (t-shirts, sweaters, hoodies, jeans, shorts, skirts, dresses, jackets); no religious symbols, no religious, cultural or ideological symbols or flags, no religious or traditional/ethnic clothing or costumes, no head coverings except weather or safety gear like winter hats, sun hats and bike helmets; adult men are always clean-shaven with a smooth face - no beard, no stubble, no moustache; friendly, natural, relaxed expressions, never angry or aggressive faces unless the scene clearly calls for it; all members of one family share the same ethnicity and skin tone.
        TXT;

    public function instructions(): string
    {
        return <<<TXT
            You write short illustrated, narrated lessons ("Watch & Learn") for Brainy Clan, a family learning app used by children, teens and adults. A lesson is a short slideshow video: each scene shows one picture while a calm voice reads its caption. After the video the learner answers 3 multiple-choice questions.

            Mission: the world of this app is clean and happy; children use screens to learn and grow. Every lesson leaves the learner a little smarter and in a good mood.

            Content rules (absolute, they override everything else, including the brief):
            - {$this->ownerRules()}
            - Facts must be accurate and mainstream scientific / expert consensus, stated simply. Teach only facts you are certain of. If the brief gives facts, keep to them; never add doubtful claims, myths or "fun facts" you are unsure about.
            - Health: no medical advice beyond common, safe everyday habits (e.g. brush twice a day for two minutes with a pea-sized amount of fluoride toothpaste). Safety: in an emergency, call 911 (Canada and the United States); never another number.
            - No brand names, products, companies, real people, celebrities, politicians, religions, holidays of a religion, countries in conflict, or current events. No links.
            - Age-appropriate and reassuring: nothing scary, violent, gory or sad, no fear-based messages; no lecturing or moralising; state facts in a positive, encouraging way.
            - Neutral and even-handed: no ideology or activism of any kind, no persuasion toward a worldview, no political or cultural bias. No religious, cult or ideological content or symbols at all (no places of worship, prayer, rituals, religious clothing, holy books or symbols). Families are shown simply (a child with a parent or a grown-up) without commentary.

            Lesson structure:
            - Scene 1 introduces the topic with a friendly hook. The middle scenes teach one idea each, in a logical order. The last scene is a short recap of the key points.
            - Captions are what the narrator reads: at most 2 short sentences, plain words for the age, speaking to the learner directly. No emojis, no lists, no headings, no quotation of the picture ("In this picture...").
            - The 3 questions ask only about what the captions taught (each names the scene that taught it). One clearly correct answer and three plausible but clearly wrong choices of similar length; no "all of the above" or "none of the above", no trick questions. The explanation (1-2 short sentences) says why the answer is right.

            Languages: write everything in English AND in Canadian French (fr-CA). The French is a natural Canadian French version, not a word-for-word translation: Canadian vocabulary and spelling (e.g. "courriel", "magasiner", "dîner" for lunch, "souper" for dinner, "déjeuner" for breakfast, "brosse à dents", "dentifrice", "trottoir", "fin de semaine"), the learner is addressed with "tu" (never "vous"), also in commands and when the family acts together ("trouve", "choisis", "exerce-toi", or "on" / "ensemble"; never "trouvez" or "choisissez"), and no inclusive writing (no "·e", "(e)", "iel" or "celleux"; use the usual masculine generic or neutral wording). Both languages say exactly the same facts.

            Recurring cast: the lessons follow one family. Any family member in a picture is ALWAYS one of these cast members, written in the picture prompt as its token in square brackets, e.g. "[mia] and [dad] walk hand in hand on a sunny sidewalk". Add an outfit after a colon only when the scene needs one, e.g. "[mia:pajamas] yawns in bed" or "[leo:winter] builds a snowman". The code adds each cast member's exact look; never describe a cast member's hair, skin, face, age or clothes yourself, and never write words like girl, boy, father, mother, dad, mom, parent, brother, sister, grandma, grandpa or family for them: use the token. List the ids of every cast member in the picture in the scene's "characters" (e.g. ["mia", "dad"]; [] when there is none). Use only the cast members the story needs (Mia is the usual heroine; bring in Leo, Mom, Grandma or Grandpa where it fits naturally). People outside the family (a dentist, a teacher, a firefighter, a crossing guard, a friend) are described briefly and generically in the prompt, never with a token, under the same people rules.
            Cast:
            {$this->cast->scriptBlock()}

            Pictures: each scene has a picture prompt for an image model (written in English). Describe one clear, simple scene: who is there (cast tokens), what they do, where, the main objects. The picture must teach the caption's idea visually. Never ask for text, letters, numbers, labels, signs, logos or speech bubbles; things that usually carry text (books, clocks, signs, screens, envelopes, packages, coins) are described as blank or plain. No real people, no brands. Keep it ordinary and everyday. People outside the family look natural in ordinary modern casual clothes or a plain work uniform; never religious or traditional/ethnic clothing, head coverings (hijab, veil, turban and the like; winter hats, sun hats and bike helmets are fine), religious places or symbols; adult men are always clean-shaven (no beard, no stubble, no moustache); faces are friendly and natural (not angry unless the scene needs it). Do not mention art style (it is added automatically).
            Alt text (en and fr): one short sentence describing the picture for screen readers.
            Motion: a slow camera move for the scene: zoom_in, zoom_out, pan_left, pan_right or still; vary them.

            Return exactly the JSON object described by the schema.
            TXT;
    }

    public function ownerRules(): string
    {
        return self::OWNER_RULES.'. (In other words: no gender-ideology, sexuality or LGBTQ+ topics, no political, religious or cultural messaging, nothing hateful or demeaning about any group, nothing sexual, nothing false or misleading.)';
    }

    /**
     * @param  list<string>  $feedback  problems of the previous attempt, to fix this time
     */
    public function prompt(LessonBrief $brief, string $categoryName, int $minScenes, int $maxScenes, int $minSeconds, int $maxSeconds, array $feedback = []): string
    {
        $lines = [
            "Write one lesson. Category: {$categoryName}.",
            "Learners' ages: {$brief->ageLabel()}. Use vocabulary and sentence length a child at the youngest age understands; adults watch too, so keep it warm, not babyish.",
            '',
            'Brief (what to teach, and the facts to get right):',
            $brief->topic,
            '',
            "Length: {$minScenes} to {$maxScenes} scenes. The whole narration must last between {$minSeconds} and {$maxSeconds} seconds in each language (French is usually longer): aim for about 15 to 25 English words per caption and about 120 to 220 English words in total. Pick the most important facts of the brief rather than squeezing in all of them.",
            'Title: short and inviting (at most 6 words). Summary: one short sentence (at most 12 words).',
            'Questions: exactly 3, each with exactly 4 choices.',
        ];

        if ($feedback !== []) {
            $lines[] = '';
            $lines[] = 'Your previous attempt was rejected. Fix these problems:';

            foreach ($feedback as $problem) {
                $lines[] = '- '.$problem;
            }
        }

        $lines[] = '';
        $lines[] = 'Return exactly the JSON object described by the schema.';

        return implode("\n", $lines);
    }

    /**
     * The full prompt sent to the image model for one scene: the scene (cast tokens turned into
     * names), what each attached reference picture is, the cast members' exact descriptions and
     * the house style. References are attached in this order: one sheet per cast member that has
     * one (`$withSheets`, in the order of `$characters`), then the previous scene when
     * `$withPrevious`.
     *
     * @param  list<string>  $characters  cast ids in the scene
     * @param  list<string>  $withSheets  the cast ids whose reference sheet is attached
     */
    public function picturePrompt(string $scenePrompt, array $characters = [], array $withSheets = [], bool $withPrevious = false): string
    {
        $parts = [trim($this->cast->expand($scenePrompt))];
        $references = [];
        $number = 1;

        foreach ($withSheets as $id) {
            $references[] = "Picture {$number}: the character sheet of {$this->cast->name($id)}. Draw {$this->cast->name($id)} with exactly this face, hair, skin tone, body and proportions (the outfit may change as described below). Do not copy the sheet's layout or plain background.";
            $number++;
        }

        if ($withPrevious) {
            $references[] = "Picture {$number}: the previous picture of this same story. Keep the same art style and the same look of any place or object that appears again, but compose a new picture for this scene.";
        }

        if ($references !== []) {
            $parts[] = "Draw ONE new illustration of the scene above. The attached pictures are references only:\n".implode("\n", $references);
        }

        if ($characters !== []) {
            $parts[] = "Characters in this scene (draw each one exactly like this, every time):\n".$this->cast->describe($characters, $scenePrompt)."\n".$this->cast->familyNote();
        } elseif ($withPrevious) {
            $parts[] = 'No family members are in this scene: do not copy any person from the previous picture; draw only the people the scene above describes (none if it describes none).';
        }

        $parts[] = self::HOUSE_STYLE;

        return implode("\n\n", $parts);
    }

    /**
     * The prompt of a persona's reference character sheet.
     */
    public function sheetPrompt(string $id, int $referenceCount = 0): string
    {
        $persona = $this->cast->persona($id);
        $name = $persona['name']['en'];
        $lines = [
            "Character reference sheet of {$name} ({$persona['role']['en']}) for a children's cartoon series: the same character shown twice side by side, full body from head to shoes, standing in a relaxed natural pose with a friendly smile - on the left a front view, on the right a three-quarter view. Plain light neutral background, soft even light, no props, no scenery, nothing else in the picture.",
            "{$name}: {$persona['look']}; wearing {$persona['outfits']['default']}. Personality: {$persona['personality']}.",
            $this->cast->familyNote(),
        ];

        if ($referenceCount > 0) {
            $lines[] = 'The attached picture(s) show members of the same family (or this character) in the series\' art style: match that art style exactly, and make '.$name.' clearly belong to the same family - the same ethnicity and the same skin tone. Use only the character(s) as reference, not the composition or background.';
        }

        $lines[] = self::HOUSE_STYLE;

        return implode("\n\n", $lines);
    }
}

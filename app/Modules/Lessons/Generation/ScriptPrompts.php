<?php

namespace App\Modules\Lessons\Generation;

/**
 * Prompts of the lesson generator: the script instructions for Claude (content rules, stable so they
 * can be cached), the per-lesson prompt built from a brief, and the house style appended to every
 * picture prompt. Bump PROMPT_VERSION when a prompt changes; it is recorded in `generation_meta`.
 */
class ScriptPrompts
{
    public const string PROMPT_VERSION = 'lessons-2026-12-22.2';

    /** The owner's content rules, verbatim. */
    public const string OWNER_RULES = 'No woke culture, No hate, No brain washing, No political or cultural bias, No misinformation, No sexual contents, No trangender or LGBTQ+ related contents';

    /** Appended to every picture prompt so all lessons share one look. */
    public const string HOUSE_STYLE = <<<'TXT'
        Art style: friendly flat cartoon illustration for a children's learning app. Soft, warm pastel colours, simple rounded shapes, clean smooth outlines, gentle even lighting, a calm uncluttered background, ordinary everyday setting. Wide 16:9 landscape picture, main subject clearly visible near the centre.
        Strict rules: absolutely no text of any kind - no letters, no words, no numbers, no digits, no captions, no labels, no signs with writing, no speech bubbles, no logos, no brands, no watermarks; books, screens, signs, packages, clocks and envelopes are blank. No real or famous people. Cartoon people have friendly simple faces, natural poses and hands with five fingers. Nothing scary, violent, gory, dangerous-looking or sad; nothing sexual; modest everyday clothes.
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
            - Neutral and even-handed: no ideology or activism of any kind, no persuasion toward a worldview, no political or cultural bias. Families are shown simply (a child with a parent or a grown-up) without commentary.

            Lesson structure:
            - Scene 1 introduces the topic with a friendly hook. The middle scenes teach one idea each, in a logical order. The last scene is a short recap of the key points.
            - Captions are what the narrator reads: at most 2 short sentences, plain words for the age, speaking to the learner directly. No emojis, no lists, no headings, no quotation of the picture ("In this picture...").
            - The 3 questions ask only about what the captions taught (each names the scene that taught it). One clearly correct answer and three plausible but clearly wrong choices of similar length; no "all of the above" or "none of the above", no trick questions. The explanation (1-2 short sentences) says why the answer is right.

            Languages: write everything in English AND in Canadian French (fr-CA). The French is a natural Canadian French version, not a word-for-word translation: Canadian vocabulary and spelling (e.g. "courriel", "magasiner", "dîner" for lunch, "souper" for dinner, "déjeuner" for breakfast, "brosse à dents", "dentifrice", "trottoir", "fin de semaine"), the learner is addressed with "tu" (never "vous"), also in commands and when the family acts together ("trouve", "choisis", "exerce-toi", or "on" / "ensemble"; never "trouvez" or "choisissez"), and no inclusive writing (no "·e", "(e)", "iel" or "celleux"; use the usual masculine generic or neutral wording). Both languages say exactly the same facts.

            Pictures: each scene has a picture prompt for an image model (written in English). Describe one clear, simple scene: who is there, what they do, where, the main objects. The picture must teach the caption's idea visually. Recurring characters keep exactly the same description in every prompt (e.g. "a cheerful girl of about seven with curly dark hair in a yellow T-shirt"). Never ask for text, letters, numbers, labels, signs, logos or speech bubbles; things that usually carry text (books, clocks, signs, screens, envelopes, packages, coins) are described as blank or plain. No real people, no brands. Keep it ordinary and everyday. Do not mention art style (it is added automatically).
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
     * The full prompt sent to the image model for one scene.
     */
    public function picturePrompt(string $scenePrompt): string
    {
        return trim($scenePrompt)."\n\n".self::HOUSE_STYLE;
    }
}

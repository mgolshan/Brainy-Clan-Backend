<?php

/*
 * Watch & Learn lessons (docs/API.md "Lessons"). The `generation` block belongs to the lesson
 * generator (app/Modules/Lessons/Generation).
 */
return [

    'media' => [
        /*
         * Disk the lesson pictures and narration are written to (config/filesystems.php `media`:
         * S3-compatible storage). Tests use Storage::fake('media').
         */
        'disk' => env('MEDIA_DISK', 'media'),

        /*
         * Public base URL every media read goes through (the CDN in front of the bucket, e.g.
         * https://cdn.brainyclan.com; locally the nginx "cdn" container, http://localhost:8091).
         * The API only ever returns URLs under it, never storage URLs.
         */
        'cdn_url' => env('MEDIA_CDN_URL'),

        /* Paths are content-hashed, so files never change and caches may keep them forever. */
        'cache_control' => 'public, max-age=31536000, immutable',
    ],

    /*
     * Allowed lesson length in seconds, per locale (sum of the scenes' durations: narration plus
     * pause, or the reading-time estimate where a clip is missing). Checked when publishing.
     */
    'min_seconds' => (int) env('LESSONS_MIN_SECONDS', 30),
    'max_seconds' => (int) env('LESSONS_MAX_SECONDS', 180),

    /* "Today's video" (GET /lessons/featured) is picked per member per UTC day. */
    'featured' => [
        'salt' => 'lessons-featured',
    ],

    /* Family view (GET /family/members/{member}/lessons): most completed lessons listed. */
    'family_view_limit' => 50,

    /*
     * AI lesson generator (Filament → Lessons → AI lesson generator, `php artisan lessons:generate`).
     * Claude writes the script (en + fr-CA), Gemini draws the pictures and reads the narration.
     * Keys: ANTHROPIC_API_KEY and GEMINI_API_KEY (config/ai.php). Run `php artisan config:cache`
     * and `docker compose restart horizon` after changing these values.
     */
    'generation' => [
        /* Script: provider name from config/ai.php and model id (platform.claude.com/docs models overview). */
        'script_provider' => env('LESSONS_AI_PROVIDER', 'anthropic'),
        'script_model' => env('LESSONS_AI_MODEL', 'claude-opus-5-6'),
        'script_max_tokens' => (int) env('LESSONS_AI_MAX_TOKENS', 16000),
        'script_timeout' => (int) env('LESSONS_AI_TIMEOUT', 240),

        /* How often the script is asked again when it fails validation (too long, bad schema, ...). */
        'script_attempts' => 3,

        /* Scenes per lesson (scene 1 introduces, the last one recaps). */
        'min_scenes' => 5,
        'max_scenes' => 8,

        /*
         * Before any narration exists, the script's length is estimated from its word count
         * (words per second of the TTS voice, measured on real clips) and must fall inside
         * `estimate_window` seconds per language, a safety margin inside min/max_seconds.
         */
        'words_per_second' => ['en' => 2.1, 'fr' => 2.4],
        'estimate_window' => [45, 150],

        /* Status of the generated question items (published together with the lesson by the admin). */
        'question_status' => 'draft',

        /* Gemini REST API (Interactions endpoint, v1beta), key from config('ai.providers.gemini.key'). */
        'gemini_url' => env('GEMINI_URL', 'https://generativelanguage.googleapis.com/v1beta/'),

        /* Pictures: Gemini image model (aistudio.google.com/docs/image-generation), 16:9 at 1K. */
        'image_model' => env('LESSONS_IMAGE_MODEL', 'gemini-nano-banana-3'),
        'image_size' => '1K',
        /*
         * Send the previous scene's picture as a reference (continuity of place and style); the cast
         * members' reference sheets are always sent for the characters of the scene.
         */
        'image_reference' => (bool) env('LESSONS_IMAGE_REFERENCE', true),
        'image_timeout' => 150,
        'image_width' => 1280,
        'image_height' => 720,
        'thumb_width' => 480,
        'thumb_height' => 270,
        /* WebP quality (0-100); ~75 gives roughly 60-150 KB for a 1280x720 flat illustration. */
        'webp_quality' => 75,
        'thumb_quality' => 72,

        /* Narration: Gemini TTS (aistudio.google.com/docs/speech-generation), one voice for every clip. */
        'tts_model' => env('LESSONS_TTS_MODEL', 'gemini-3.8-flash-tts'),
        'tts_voice' => env('LESSONS_TTS_VOICE', 'Sulafat'),
        'tts_style' => 'warm, calm and clear, like a friendly teacher reading to children; unhurried, natural pace',
        'tts_styles' => [
            'en' => 'warm, calm and clear North American English, like a friendly teacher reading to children; unhurried, natural pace',
            'fr' => 'chaleureux, calme et clair, en français canadien (accent québécois léger et naturel), comme un enseignant bienveillant qui lit aux enfants; débit posé et naturel',
        ],
        'tts_timeout' => 90,

        /* Gemini 429 on a per-minute limit: wait (its retryDelay, 5-90 s) up to this many times per call. */
        'rate_limit_waits' => 4,
        /*
         * Requests per minute this app allows itself per model, below Gemini's Tier 1 limits (TTS 10,
         * Nano Banana 100 RPM): calls are spaced evenly (60 / rpm seconds apart) across all processes
         * through the cache, so a run never hits the per-minute limit. 0 or null = no pacing.
         */
        'requests_per_minute' => [
            'tts' => (int) env('LESSONS_TTS_RPM', 8),
            'image' => (int) env('LESSONS_IMAGE_RPM', 60),
        ],
        /* MP3 encoding with ffmpeg (mono). */
        'mp3_bitrate' => '64k',
        'ffmpeg' => env('FFMPEG_BINARY', 'ffmpeg'),
        'ffprobe' => env('FFPROBE_BINARY', 'ffprobe'),

        /*
         * Allowed total narration length per locale, in seconds (sum of the measured clips plus
         * the scene pause). Outside it the script is rewritten (shorter / longer) up to
         * `length_attempts` times, then the lesson is left in `draft` with a clear error.
         */
        'min_seconds' => (int) env('LESSONS_MIN_SECONDS', 30),
        'max_seconds' => (int) env('LESSONS_MAX_SECONDS', 180),
        'length_attempts' => 2,

        /*
         * A queued job stops starting new picture / clip calls after this many seconds and queues
         * itself again to continue (Horizon's `ai` supervisor kills jobs after 420 s).
         */
        'job_budget_seconds' => 240,

        'queue_connection' => env('LESSONS_AI_QUEUE_CONNECTION', 'redis-ai'),
        'queue' => env('LESSONS_AI_QUEUE', 'ai'),

        /* The recurring lesson cast (personas, looks, outfits); sheets live in lesson_cast_members. */
        'cast_file' => database_path('data/lessons/cast.php'),

        /*
         * Claude model that tags existing scenes with cast ids and rewrites their picture prompts to
         * use cast tokens (`lessons:cast-retag`); a cheaper model is enough for this edit.
         */
        'retag_model' => env('LESSONS_RETAG_MODEL', 'claude-sonnet-5-6'),

        /*
         * Narration of a whole lesson language in ONE TTS request (captions separated by long
         * pauses, split again at the longest silences with ffmpeg): saves the daily TTS quota.
         * When the split does not match the captions, that lesson falls back to one request per
         * scene. `batch_pause` is put between captions; `split_*` tune the silence detection.
         */
        'tts_batch' => (bool) env('LESSONS_TTS_BATCH', true),
        'tts_batch_pause' => '<long pause> <long pause>',
        'split_noise_db' => -40,
        'split_min_silence' => 0.45,

        /*
         * Brief files for `lessons:generate` (name => file, in run order); `--briefs=name` picks
         * one file, `--all` alone runs every file. Slugs are unique across all files.
         */
        'briefs_files' => [
            'starter' => database_path('data/lessons/starter.php'),
            'batch2' => database_path('data/lessons/batch2.php'),
            'batch3' => database_path('data/lessons/batch3.php'),
        ],
    ],

];

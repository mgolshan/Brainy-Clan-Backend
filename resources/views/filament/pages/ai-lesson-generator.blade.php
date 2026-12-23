<x-filament-panels::page>
    @if (! $this->isConfigured())
        <x-filament::section icon="heroicon-o-exclamation-triangle" icon-color="warning">
            <x-slot name="heading">AI lesson generation is not configured</x-slot>
            Set <code>ANTHROPIC_API_KEY</code> and <code>GEMINI_API_KEY</code> in <code>.env</code>, then run
            <code>docker compose exec app php artisan config:cache</code> and <code>docker compose restart app horizon</code>.
            See docs/OPERATIONS_HANDBOOK.md "Lesson generation". Existing lessons are listed below.
        </x-filament::section>
    @endif

    <x-filament::section>
        <x-slot name="heading">New lesson</x-slot>
        <x-slot name="description">
            Claude writes a 5-8 scene script with 3 questions in English and Canadian French; Gemini draws the pictures
            (one house style, no text) and reads the narration (30-180 seconds per language). The lesson is saved as
            "review" and never reaches players until an editor publishes it. Content rules sent with every lesson:
            no woke culture, no hate, no brain washing, no political or cultural bias, no misinformation, no sexual
            contents, no transgender or LGBTQ+ related contents; mainstream facts only, no medical advice beyond
            everyday habits, no brands.
        </x-slot>

        <form wire:submit="generate" style="display:flex; flex-direction:column; gap:1rem;">
            {{ $this->form }}

            <div>
                <x-filament::button type="submit" icon="heroicon-o-sparkles" :disabled="! $this->isConfigured()">
                    Generate lesson
                </x-filament::button>
            </div>
        </form>
    </x-filament::section>

    {{ $this->table }}
</x-filament-panels::page>

<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">One family in every lesson</x-slot>
        <x-slot name="description">
            Picture prompts name family members only as tokens such as <code>[mia]</code> or <code>[dad:winter]</code>.
            The generator adds each persona's exact description below and sends its reference sheet with every
            picture, so faces, skin tone and clothes stay the same. {{ $this->familyNote() }}
            Descriptions live in <code>database/data/lessons/cast.php</code>.
        </x-slot>
    </x-filament::section>

    <div style="display:grid; grid-template-columns:repeat(auto-fill, minmax(26rem, 1fr)); gap:1rem;">
        @foreach ($this->personas() as $persona)
            <x-filament::section wire:key="persona-{{ $persona['id'] }}">
                <x-slot name="heading">{{ $persona['name'] }} / {{ $persona['name_fr'] }} <code style="opacity:.6;">[{{ $persona['id'] }}]</code></x-slot>
                <x-slot name="description">{{ $persona['role'] }}, about {{ $persona['age'] }}</x-slot>

                @if ($persona['sheet_url'])
                    <a href="{{ $persona['sheet_url'] }}" target="_blank" rel="noopener">
                        <img src="{{ $persona['sheet_url'] }}" alt="Reference sheet of {{ $persona['name'] }}" style="width:100%; border-radius:.5rem; margin-bottom:.75rem;">
                    </a>
                @else
                    <p style="opacity:.7; margin-bottom:.75rem;">No reference sheet yet: pictures of {{ $persona['name'] }} use the description only.</p>
                @endif

                <div style="display:flex; flex-direction:column; gap:.4rem; font-size:.875rem;">
                    <div><strong>Look:</strong> {{ $persona['look'] }}</div>
                    <div><strong>Personality:</strong> {{ $persona['personality'] }}</div>
                    <div><strong>Outfits:</strong>
                        <ul style="margin:.25rem 0 0 1.1rem; list-style:disc;">
                            @foreach ($persona['outfits'] as $key => $outfit)
                                <li><code>{{ $key }}</code>: {{ $outfit }}</li>
                            @endforeach
                        </ul>
                    </div>
                    @if (! empty($persona['meta']['generated_at']))
                        <div style="opacity:.6;">Sheet drawn {{ $persona['meta']['generated_at'] }} ({{ $persona['meta']['references'] ?? '' }})</div>
                    @endif
                    @if (! empty($persona['meta']['error']))
                        <div style="color:rgb(220 38 38);">Last regeneration failed: {{ $persona['meta']['error'] }}</div>
                    @endif
                </div>

                @if ($this->canRegenerate())
                    <div style="margin-top:.75rem;">
                        <x-filament::button color="gray" size="sm" icon="heroicon-o-arrow-path"
                            wire:click="regenerateSheet('{{ $persona['id'] }}')"
                            wire:confirm="Draw a new reference sheet for {{ $persona['name'] }}? It replaces the current one and changes how {{ $persona['name'] }} looks in every picture drawn afterwards (one paid Gemini picture).">
                            Regenerate sheet
                        </x-filament::button>
                    </div>
                @endif
            </x-filament::section>
        @endforeach
    </div>

    <x-filament::section>
        <x-slot name="heading">People outside the family</x-slot>
        <x-slot name="description">Described in the picture prompt itself, generically and under the same people rules (ordinary clothes or a plain uniform, friendly faces, men clean-shaven).</x-slot>
        <ul style="list-style:disc; margin-left:1.1rem; font-size:.875rem;">
            @foreach ($this->extras() as $key => $extra)
                <li><code>{{ $key }}</code>: {{ $extra }}</li>
            @endforeach
        </ul>
    </x-filament::section>
</x-filament-panels::page>

{{-- Lesson preview (Filament → Lessons → Preview): the scenes in order, media from the CDN. --}}
<div style="display:flex; flex-direction:column; gap:1.25rem;">
    @forelse ($scenes as $scene)
        <div style="display:grid; grid-template-columns: minmax(0, 3fr) minmax(0, 2fr); gap:1rem; align-items:start;">
            <div style="aspect-ratio:16/9; background:#1f2937; border-radius:.5rem; overflow:hidden; display:flex; align-items:center; justify-content:center;">
                @if ($scene['image_url'])
                    <img src="{{ $scene['image_url'] }}" alt="{{ $scene['alt_en'] }}" loading="lazy" style="width:100%; height:100%; object-fit:cover;">
                @else
                    <span style="color:#9ca3af; font-size:.85rem;">No picture yet</span>
                @endif
            </div>
            <div style="display:flex; flex-direction:column; gap:.5rem; font-size:.9rem;">
                <div style="font-weight:600;">Scene {{ $scene['position'] }} · {{ $scene['motion'] }}</div>
                <div><span style="font-weight:600;">EN</span> ({{ $scene['seconds_en'] }} s): {{ $scene['caption_en'] ?? '—' }}</div>
                @if ($scene['audio_en'])
                    <audio controls preload="none" src="{{ $scene['audio_en'] }}" style="width:100%;"></audio>
                @endif
                <div><span style="font-weight:600;">FR</span> ({{ $scene['seconds_fr'] }} s): {{ $scene['caption_fr'] ?? '—' }}</div>
                @if ($scene['audio_fr'])
                    <audio controls preload="none" src="{{ $scene['audio_fr'] }}" style="width:100%;"></audio>
                @endif
            </div>
        </div>
    @empty
        <div style="color:#6b7280;">This lesson has no scenes yet.</div>
    @endforelse
</div>

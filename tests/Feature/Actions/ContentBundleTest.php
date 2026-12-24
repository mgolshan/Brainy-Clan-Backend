<?php

use App\Modules\Content\Actions\ExportContentBundle;
use App\Modules\Content\Actions\ImportContentBundle;
use App\Modules\Content\Models\Category;
use App\Modules\Content\Models\ContentItem;
use App\Modules\Content\Models\Tag;
use App\Modules\Content\Support\ContentBundle;
use App\Modules\Content\Support\ContentBundleException;
use App\Modules\Lessons\Models\Lesson;
use App\Modules\Lessons\Models\LessonCastMember;
use App\Modules\Lessons\Models\LessonCategory;
use App\Modules\Lessons\Models\LessonScene;
use App\Modules\Lessons\Support\MediaStorage;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Shipping dev content to production (docs/DEPLOY.md "Shipping content from dev"):
 * `content:export` writes a bundle of lessons (scenes, questions, cast, media) and admin-made
 * content items; `content:import` checks it and upserts by stable keys, never deleting.
 */
beforeEach(function () {
    Storage::fake('media');
    $this->bundle = sys_get_temp_dir().'/content-bundle-test-'.Str::random(8);
});

afterEach(function () {
    File::deleteDirectory($this->bundle);
    File::delete($this->bundle.'.zip');
});

/**
 * A published lesson (2 scenes with picture + en/fr narration, a thumbnail, 2 questions per
 * locale, one tagged), a draft lesson, a cast member and their media on the fake disk.
 *
 * @return array{lesson: Lesson, draft: Lesson, category: LessonCategory}
 */
function cbContent(): array
{
    $content = Category::factory()->create(['slug' => 'cb-health']);
    $category = LessonCategory::factory()->create(['slug' => 'cb-lessons', 'content_category_id' => $content->id]);
    $media = app(MediaStorage::class);

    $lesson = Lesson::factory()->inCategory($category)->withQuestions(2)->create(['slug' => 'cb-teeth', 'status' => Lesson::STATUS_PUBLISHED]);
    $lesson->update(['thumbnail_path' => $media->put($lesson, 'thumb', 'thumb-bytes', 'webp')]);

    foreach ([1, 2] as $position) {
        LessonScene::factory()->create([
            'lesson_id' => $lesson->id,
            'position' => $position,
            'characters' => ['mia'],
            'image_path' => $media->put($lesson, "s{$position}", "picture {$position}", 'webp'),
            'audio_paths' => [
                'en' => $media->put($lesson, "s{$position}-en", "voice en {$position}", 'mp3'),
                'fr' => $media->put($lesson, "s{$position}-fr", "voix fr {$position}", 'mp3'),
            ],
        ]);
    }

    $lesson->questions()->first()?->tags()->attach(Tag::query()->create(['name' => 'hygiene'])->id);

    $draft = Lesson::factory()->draft()->inCategory($category)->withScenes(1)->create(['slug' => 'cb-draft']);

    LessonCastMember::query()->create(['persona' => 'mia', 'sheet_path' => $media->putCast('mia', 'mia-sheet', 'png'), 'sheet_meta' => ['model' => 'x']]);

    return ['lesson' => $lesson, 'draft' => $draft, 'category' => $category];
}

/**
 * Everything a bundle describes, as bundle rows (stable keys only, no ids).
 *
 * @return array<string, mixed>
 */
function cbSnapshot(): array
{
    $categorySlugs = Category::query()->pluck('slug', 'id')->all();
    $lessonCategorySlugs = LessonCategory::query()->pluck('slug', 'id')->all();

    return ContentBundle::normalize([
        'lessons' => Lesson::query()->with(['scenes', 'questions.tags'])->orderBy('slug')->get()->map(fn (Lesson $lesson): array => [
            ...ContentBundle::lessonRow($lesson, $lessonCategorySlugs[$lesson->lesson_category_id]),
            'scenes' => $lesson->scenes->map(fn (LessonScene $s): array => ContentBundle::sceneRow($s, $lesson->slug))->all(),
            'questions' => $lesson->questions->map(fn (ContentItem $i): array => ContentBundle::itemRow($i, $categorySlugs[$i->category_id], $lesson->slug))->sortBy('source_ref')->values()->all(),
        ])->all(),
        'cast' => LessonCastMember::query()->orderBy('persona')->get()->map(fn ($m): array => ContentBundle::castRow($m))->all(),
        'items' => ContentItem::query()->with('tags')->whereNull('lesson_id')->orderBy('source_ref')->get()
            ->map(fn (ContentItem $i): array => ContentBundle::itemRow($i, $categorySlugs[$i->category_id], null))->all(),
    ]);
}

/** Removes every lesson row, admin item, the cast and the media (a fresh target). */
function cbWipe(): void
{
    ContentItem::query()->delete();
    LessonScene::query()->delete();
    Lesson::query()->delete();
    LessonCategory::query()->delete();
    LessonCastMember::query()->delete();
    Storage::fake('media');
}

it('round-trips lessons, scenes, questions, cast and media through export, wipe and import', function () {
    ['lesson' => $lesson] = cbContent();
    $admin = ContentItem::factory()->create(['category_id' => Category::query()->where('slug', 'cb-health')->value('id'), 'source' => 'manual', 'source_ref' => null]);

    $result = app(ExportContentBundle::class)->handle($this->bundle);

    expect($result['counts'])->toMatchArray([
        'lesson_categories' => 1, 'lessons' => 1, 'lesson_scenes' => 2, 'lesson_questions' => 4,
        'cast_members' => 1, 'content_items' => 1, 'categories' => 1, 'media' => 8,
    ])->and($admin->refresh()->source_ref)->toStartWith(ContentBundle::ADMIN_REF_PREFIX)
        ->and(File::exists($this->bundle.'/'.ContentBundle::MANIFEST))->toBeTrue();

    Lesson::query()->where('slug', 'cb-draft')->delete();
    $before = cbSnapshot();
    $mediaPaths = Storage::disk('media')->allFiles();

    cbWipe();
    $report = app(ImportContentBundle::class)->handle($this->bundle);

    expect(cbSnapshot())->toBe($before)
        ->and($report['media'])->toBe(['uploaded' => 8, 'present' => 0])
        ->and($report['counts']['lessons']['created'])->toBe(1)
        ->and(Lesson::query()->where('slug', 'cb-teeth')->value('uuid'))->toBe($lesson->uuid)
        ->and(Lesson::query()->where('slug', 'cb-draft')->exists())->toBeFalse();

    foreach ($mediaPaths as $path) {
        Storage::disk('media')->assertExists($path);
    }
});

it('is idempotent: a second import, or an import into the source, changes nothing', function () {
    cbContent();
    app(ExportContentBundle::class)->handle($this->bundle);

    $source = app(ImportContentBundle::class)->handle($this->bundle);
    expect($source['changes'])->toBe(0)->and($source['media'])->toBe(['uploaded' => 0, 'present' => 8]);

    cbWipe();
    expect(app(ImportContentBundle::class)->handle($this->bundle)['changes'])->toBeGreaterThan(0);
    $snapshot = cbSnapshot();
    $second = app(ImportContentBundle::class)->handle($this->bundle);

    expect($second['changes'])->toBe(0)
        ->and(collect($second['counts'])->sum('unchanged'))->toBe(1 + 1 + 1 + 1 + 2 + 4)
        ->and(cbSnapshot())->toBe($snapshot);

    $this->artisan('content:import', ['path' => $this->bundle])->expectsOutputToContain('Nothing to change.')->assertSuccessful();
});

it('changes nothing on a dry run but reports what would change', function () {
    cbContent();
    app(ExportContentBundle::class)->handle($this->bundle);
    cbWipe();

    $report = app(ImportContentBundle::class)->handle($this->bundle, dryRun: true);

    expect($report['dry_run'])->toBeTrue()
        ->and($report['counts']['lessons']['created'])->toBe(1)
        ->and($report['counts']['lesson_questions']['created'])->toBe(4)
        ->and($report['media']['uploaded'])->toBe(8)
        ->and(Lesson::query()->count())->toBe(0)
        ->and(ContentItem::query()->whereNotNull('lesson_id')->count())->toBe(0)
        ->and(LessonCastMember::query()->count())->toBe(0)
        ->and(Storage::disk('media')->allFiles())->toBe([]);

    $this->artisan('content:import', ['path' => $this->bundle, '--dry-run' => true])
        ->expectsOutputToContain('[dry run]')->assertSuccessful();
    expect(Lesson::query()->count())->toBe(0);
});

it('refuses a bundle whose files do not match their sha256, or with unlisted files', function () {
    cbContent();
    app(ExportContentBundle::class)->handle($this->bundle);
    cbWipe();

    $file = $this->bundle.'/data/lessons.json';
    File::put($file, str_replace('cb-teeth', 'cb-tampered', (string) File::get($file)));

    expect(fn () => app(ImportContentBundle::class)->handle($this->bundle))
        ->toThrow(ContentBundleException::class, 'data/lessons.json: sha256 mismatch');
    $this->artisan('content:import', ['path' => $this->bundle])->assertFailed();

    expect(Lesson::query()->count())->toBe(0)->and(Storage::disk('media')->allFiles())->toBe([]);

    File::put($file, str_replace('cb-tampered', 'cb-teeth', (string) File::get($file)));
    File::put($this->bundle.'/media/extra.txt', 'x');

    expect(fn () => app(ImportContentBundle::class)->handle($this->bundle))
        ->toThrow(ContentBundleException::class, 'media/extra.txt is not listed in the manifest');
});

it('refuses a newer bundle format and an export with missing media', function () {
    cbContent();
    app(ExportContentBundle::class)->handle($this->bundle);

    $manifestFile = $this->bundle.'/'.ContentBundle::MANIFEST;
    $manifest = json_decode((string) File::get($manifestFile), true);
    File::put($manifestFile, (string) json_encode([...$manifest, 'format_version' => ContentBundle::FORMAT_VERSION + 1]));

    expect(fn () => app(ImportContentBundle::class)->handle($this->bundle))
        ->toThrow(ContentBundleException::class, 'Unsupported bundle format version');

    $scene = LessonScene::query()->whereRelation('lesson', 'slug', 'cb-teeth')->firstOrFail();
    Storage::disk('media')->delete((string) $scene->image_path);

    expect(fn () => app(ExportContentBundle::class)->handle($this->bundle.'-2'))
        ->toThrow(ContentBundleException::class, 'is missing on the media disk');
    File::deleteDirectory($this->bundle.'-2');
});

it('maps foreign keys by slug onto a target with different ids', function () {
    ['lesson' => $lesson] = cbContent();
    app(ExportContentBundle::class)->handle($this->bundle);
    $oldCategoryId = Category::query()->where('slug', 'cb-health')->value('id');

    cbWipe();
    Category::query()->whereKey($oldCategoryId)->delete();
    Category::factory()->count(3)->create();
    LessonCategory::factory()->count(2)->create();
    Lesson::factory()->count(2)->create();

    $report = app(ImportContentBundle::class)->handle($this->bundle);

    $category = Category::query()->where('slug', 'cb-health')->firstOrFail();
    $lessonCategory = LessonCategory::query()->where('slug', 'cb-lessons')->firstOrFail();
    $imported = Lesson::query()->where('slug', 'cb-teeth')->firstOrFail();

    expect($report['counts']['categories']['created'])->toBe(1)
        ->and($category->id)->not->toBe($oldCategoryId)
        ->and($lessonCategory->content_category_id)->toBe($category->id)
        ->and($imported->id)->not->toBe($lesson->id)
        ->and($imported->lesson_category_id)->toBe($lessonCategory->id)
        ->and($imported->scenes()->count())->toBe(2)
        ->and($imported->questions()->pluck('category_id')->unique()->all())->toBe([$category->id])
        ->and(Tag::query()->where('name', 'hygiene')->firstOrFail()->contentItems()->value('lesson_id'))->toBe($imported->id)
        ->and(Lesson::query()->count())->toBe(3);
});

it('updates changed rows, keeps target-only rows and the target is_active choice', function () {
    ['lesson' => $lesson, 'category' => $category] = cbContent();
    app(ExportContentBundle::class)->handle($this->bundle);

    $lesson->update(['title' => ['en' => 'Changed on prod', 'fr' => 'Changé']]);
    $category->update(['is_active' => false]);
    LessonScene::factory()->create(['lesson_id' => $lesson->id, 'position' => 3]);
    $extra = ContentItem::factory()->create(['lesson_id' => $lesson->id, 'lesson_position' => 9, 'category_id' => $category->content_category_id]);

    $report = app(ImportContentBundle::class)->handle($this->bundle);

    expect($report['counts']['lessons']['updated'])->toBe(1)
        ->and($lesson->refresh()->title['en'])->not->toBe('Changed on prod')
        ->and($category->refresh()->is_active)->toBeFalse()
        ->and($report['counts']['lesson_categories']['unchanged'])->toBe(1)
        ->and($lesson->scenes()->count())->toBe(3)
        ->and(ContentItem::query()->whereKey($extra->id)->exists())->toBeTrue()
        ->and(implode("\n", $report['warnings']))->toContain('scene 3 exists only on the target')
        ->and(implode("\n", $report['warnings']))->toContain("question #{$extra->id}");
});

it('exports admin-made items but not seed items, gives them stable refs and warns about edited seed items', function () {
    $category = Category::factory()->create(['slug' => 'cb-quiz']);
    $seed = ContentItem::factory()->create(['category_id' => $category->id, 'source' => 'seed', 'source_ref' => 'seed:q:1:en']);
    $ai = ContentItem::factory()->create(['category_id' => $category->id, 'source' => 'ai', 'source_ref' => 'ai:en:abc', 'status' => ContentItem::STATUS_REVIEW]);
    $manual = ContentItem::factory()->create(['category_id' => $category->id, 'source' => 'manual', 'source_ref' => null]);
    $csv = ContentItem::factory()->create(['category_id' => $category->id, 'source' => 'csv', 'source_ref' => 'capitals-001']);
    $draft = ContentItem::factory()->create(['category_id' => $category->id, 'source' => 'ai', 'source_ref' => 'ai:en:draft', 'status' => ContentItem::STATUS_DRAFT]);
    $seed->update(['difficulty' => 7]);

    $result = app(ExportContentBundle::class)->handle($this->bundle, lessons: false);
    $refs = array_column(json_decode((string) File::get($this->bundle.'/data/content_items.json'), true), 'source_ref');
    $manualRef = (string) $manual->refresh()->source_ref;

    expect($refs)->toEqualCanonicalizing(['ai:en:abc', $manualRef, 'capitals-001'])
        ->and($manualRef)->toStartWith(ContentBundle::ADMIN_REF_PREFIX)
        ->and($result['refs_assigned'])->toBe(1)
        ->and($result['counts']['lessons'])->toBe(0)
        ->and(implode("\n", $result['warnings']))->toContain('seed:q:1:en');

    app(ExportContentBundle::class)->handle($this->bundle.'-drafts', lessons: false, statuses: ['draft']);
    expect(array_column(json_decode((string) File::get($this->bundle.'-drafts/data/content_items.json'), true), 'source_ref'))->toBe(['ai:en:draft']);
    File::deleteDirectory($this->bundle.'-drafts');

    ContentItem::query()->whereKey([$ai->id, $manual->id, $csv->id, $draft->id])->delete();
    $report = app(ImportContentBundle::class)->handle($this->bundle);

    expect($report['counts']['content_items']['created'])->toBe(3)
        ->and(ContentItem::query()->where('source_ref', $manualRef)->exists())->toBeTrue()
        ->and(ContentItem::query()->where('source_ref', 'seed:q:1:en')->value('difficulty'))->toBe(7)
        ->and(app(ImportContentBundle::class)->handle($this->bundle)['changes'])->toBe(0);
});

it('writes and reads a .zip bundle through the commands', function () {
    cbContent();
    $zip = $this->bundle.'.zip';

    $this->artisan('content:export', ['path' => $zip, '--lessons' => true])
        ->expectsOutputToContain('Bundle written to')->assertSuccessful();
    expect(File::exists($zip))->toBeTrue();

    cbWipe();
    $this->artisan('content:import', ['path' => $zip])->expectsOutputToContain('Imported:')->assertSuccessful();

    expect(Lesson::query()->where('slug', 'cb-teeth')->exists())->toBeTrue()
        ->and(ContentItem::query()->whereNotNull('lesson_id')->count())->toBe(4);
});

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Lessons ("Watch & Learn", docs/API.md "Lessons"): categories, lessons, their scenes, lesson
     * questions (`content_items.lesson_id`, ordered by `lesson_position`) and lesson play sessions
     * (`play_sessions.mode = lesson`, `lesson_id`, `practice`).
     *
     * `lesson_categories.content_category_id` (addition to the contract): the content category the
     * lesson questions, sessions and point entries are filed under (those columns are required), so
     * goals, stats and the ledger treat lesson points like play points.
     */
    public function up(): void
    {
        Schema::create('lesson_categories', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 64)->unique();
            $table->json('name');
            $table->string('icon', 32)->nullable();
            $table->unsignedInteger('sort')->default(0);
            $table->unsignedTinyInteger('min_age')->nullable();
            $table->unsignedTinyInteger('max_age')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('content_category_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->timestamps();

            $table->index(['is_active', 'sort']);
        });

        Schema::create('lessons', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('lesson_category_id')->constrained()->restrictOnDelete();
            $table->string('slug', 96)->unique();
            $table->unsignedInteger('sort')->default(0);
            $table->json('title');
            $table->json('summary')->nullable();
            $table->unsignedTinyInteger('min_age')->nullable();
            $table->unsignedTinyInteger('max_age')->nullable();
            $table->string('status', 16)->default('draft');
            $table->string('thumbnail_path')->nullable();
            $table->string('source', 16)->default('manual');
            $table->json('generation_meta')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->index(['lesson_category_id', 'status', 'sort']);
            $table->index(['status', 'sort']);
        });

        Schema::create('lesson_scenes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lesson_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('image_path')->nullable();
            $table->text('image_prompt')->nullable();
            $table->json('image_alt')->nullable();
            $table->json('caption')->nullable();
            $table->json('audio_paths')->nullable();
            $table->json('audio_durations_ms')->nullable();
            $table->string('motion', 16)->default('still');
            $table->timestamps();

            $table->unique(['lesson_id', 'position']);
        });

        Schema::table('content_items', function (Blueprint $table) {
            $table->foreignId('lesson_id')->nullable()->after('category_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('lesson_position')->nullable()->after('lesson_id');

            $table->index(['lesson_id', 'lesson_position']);
        });

        Schema::table('play_sessions', function (Blueprint $table) {
            $table->foreignId('lesson_id')->nullable()->after('round_position')->constrained()->nullOnDelete();
            $table->boolean('practice')->default(false)->after('lesson_id');

            $table->index(['member_id', 'lesson_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('play_sessions', function (Blueprint $table) {
            $table->dropIndex(['member_id', 'lesson_id', 'status']);
            $table->dropConstrainedForeignId('lesson_id');
            $table->dropColumn('practice');
        });

        Schema::table('content_items', function (Blueprint $table) {
            $table->dropIndex(['lesson_id', 'lesson_position']);
            $table->dropConstrainedForeignId('lesson_id');
            $table->dropColumn('lesson_position');
        });

        Schema::dropIfExists('lesson_scenes');
        Schema::dropIfExists('lessons');
        Schema::dropIfExists('lesson_categories');
    }
};

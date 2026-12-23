<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The recurring lesson cast (database/data/lessons/cast.php): each persona's approved
     * reference sheet (a picture on the `media` disk sent with every scene that shows the persona),
     * and the cast ids shown in each scene (`lesson_scenes.characters`, e.g. ["mia", "dad"]).
     */
    public function up(): void
    {
        Schema::create('lesson_cast_members', function (Blueprint $table) {
            $table->id();
            $table->string('persona', 32)->unique();
            $table->string('sheet_path')->nullable();
            $table->json('sheet_meta')->nullable();
            $table->timestamps();
        });

        Schema::table('lesson_scenes', function (Blueprint $table) {
            $table->json('characters')->nullable()->after('image_prompt');
        });
    }

    public function down(): void
    {
        Schema::table('lesson_scenes', function (Blueprint $table) {
            $table->dropColumn('characters');
        });

        Schema::dropIfExists('lesson_cast_members');
    }
};

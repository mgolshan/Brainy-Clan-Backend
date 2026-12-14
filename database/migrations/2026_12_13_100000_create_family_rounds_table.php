<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Family round ("Pass the tablet", docs/API.md "Family round"): one round started by a member,
     * holding one hidden play session per player (`play_sessions.mode = family_round`). The
     * sessions point at their round and keep the player's place in the turn order
     * (`round_position`, 0-based); the round items are the sessions' items.
     */
    public function up(): void
    {
        Schema::create('family_rounds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->foreignId('started_by_member_id')->constrained('family_members')->cascadeOnDelete();
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedTinyInteger('turns_per_player');
            $table->string('status', 16)->default('active');
            $table->timestamp('started_at');
            $table->timestamp('last_activity_at');
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['started_by_member_id', 'status']);
            $table->index(['status', 'last_activity_at']);
        });

        Schema::table('play_sessions', function (Blueprint $table) {
            $table->foreignId('family_round_id')->nullable()->after('mode')->constrained()->nullOnDelete();
            $table->unsignedTinyInteger('round_position')->nullable()->after('family_round_id');
        });
    }

    public function down(): void
    {
        Schema::table('play_sessions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('family_round_id');
            $table->dropColumn('round_position');
        });

        Schema::dropIfExists('family_rounds');
    }
};

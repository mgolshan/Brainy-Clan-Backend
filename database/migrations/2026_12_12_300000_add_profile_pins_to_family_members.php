<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Profile PINs (docs/API.md "Shared devices and profile PINs"): the hashed PIN, who manages it
     * (`self` or `admin`) and the per-member lockout (wrong PINs in a row since the last lock, the
     * number of locks so far for the 5 / 15 / 60 min escalation, and the end of the current lock).
     */
    public function up(): void
    {
        Schema::table('family_members', function (Blueprint $table) {
            $table->string('pin_hash')->nullable()->after('chat_last_read_id');
            $table->string('pin_managed_by', 10)->nullable()->after('pin_hash');
            $table->timestamp('pin_updated_at')->nullable()->after('pin_managed_by');
            $table->unsignedSmallInteger('pin_failed_attempts')->default(0)->after('pin_updated_at');
            $table->unsignedSmallInteger('pin_lock_level')->default(0)->after('pin_failed_attempts');
            $table->timestamp('pin_locked_until')->nullable()->after('pin_lock_level');
        });
    }

    public function down(): void
    {
        Schema::table('family_members', function (Blueprint $table) {
            $table->dropColumn(['pin_hash', 'pin_managed_by', 'pin_updated_at', 'pin_failed_attempts', 'pin_lock_level', 'pin_locked_until']);
        });
    }
};

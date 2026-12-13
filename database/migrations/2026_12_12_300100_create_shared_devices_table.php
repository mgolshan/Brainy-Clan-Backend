<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Shared devices (docs/API.md "Shared devices and profile PINs"): one row per device an adult
     * admin turned into a "Family device". Only the SHA-256 of the device key is stored; turning a
     * device off deletes its row (and revokes the tokens bound to it first).
     *
     * `devices.shared_device_id` binds a profile token's device row to its shared device;
     * `devices.signed_in_via` tells a real sign-in (`sign_in`) from a profile switch (`switch`) for
     * the 10-minute "fresh token" rule of `PUT /me/pin`.
     */
    public function up(): void
    {
        Schema::create('shared_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->string('name', 40);
            $table->string('platform', 10);
            $table->char('key_hash', 64)->unique();
            $table->foreignId('created_by_member_id')->nullable()->constrained('family_members')->nullOnDelete();
            $table->timestamp('last_switch_at')->nullable();
            $table->timestamps();

            $table->index(['family_id', 'id']);
        });

        Schema::table('devices', function (Blueprint $table) {
            $table->foreignId('shared_device_id')->nullable()->after('personal_access_token_id')
                ->constrained('shared_devices')->nullOnDelete();
            $table->string('signed_in_via', 10)->default('sign_in')->after('shared_device_id');
        });
    }

    public function down(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('shared_device_id');
            $table->dropColumn('signed_in_via');
        });

        Schema::dropIfExists('shared_devices');
    }
};

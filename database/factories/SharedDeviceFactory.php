<?php

namespace Database\Factories;

use App\Modules\Family\Models\Family;
use App\Modules\Family\Models\SharedDevice;
use App\Modules\Identity\Models\Device;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SharedDevice>
 */
class SharedDeviceFactory extends Factory
{
    protected $model = SharedDevice::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'family_id' => Family::factory(),
            'name' => fake()->randomElement(['Living room tablet', 'Kitchen iPad', 'Class tablet']),
            'platform' => fake()->randomElement(Device::PLATFORMS),
            'key_hash' => SharedDevice::hashKey(SharedDevice::generateKey()),
            'created_by_member_id' => null,
            'last_switch_at' => null,
        ];
    }

    /**
     * Use this plain device key (the test keeps it to call the device-key endpoints).
     */
    public function withKey(string $key): static
    {
        return $this->state(fn () => ['key_hash' => SharedDevice::hashKey($key)]);
    }
}

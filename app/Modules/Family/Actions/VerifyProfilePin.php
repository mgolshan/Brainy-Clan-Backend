<?php

namespace App\Modules\Family\Actions;

use App\Modules\Core\Exceptions\ApiException;
use App\Modules\Family\Models\FamilyMember;
use App\Modules\Family\Models\SharedDevice;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

/**
 * Checks a profile PIN with the PIN lockout (docs/API.md "Shared devices and profile PINs" →
 * "PIN lockout"), for every check: switch, setup, `current_pin`.
 *
 * - Per PIN owner (the member whose PIN was typed; stored on the member row): 5 wrong in a row →
 *   locked 5 min, the next 5 wrong → 15 min, after that every 5 wrong → 60 min. A right PIN
 *   resets the count and the escalation; so does an admin setting or clearing the PIN
 *   ({@see self::resetColumns()}).
 * - Per shared device (cache, like the sign-in lockout): 30 wrong PINs within 1 h → the device's
 *   switching is locked 15 min ({@see self::ensureDeviceAllowed()}).
 *
 * Wrong PIN → 422 `pin_incorrect` (`attempts_left`). The wrong PIN that starts a lock, and every
 * check while locked → 429 `pin_locked` (`retry_after`); while locked the PIN is not checked. The
 * member row is locked for the check, so parallel guesses are counted one by one.
 */
class VerifyProfilePin
{
    public const int ATTEMPTS = 5;

    /** Lock minutes per lock level (the last one repeats). */
    public const array LOCK_MINUTES = [5, 15, 60];

    public const int DEVICE_ATTEMPTS = 30;

    public const int DEVICE_WINDOW_SECONDS = 3600;

    public const int DEVICE_LOCK_SECONDS = 900;

    private const string PREFIX = 'pin-lockout:device:';

    /** Member columns the check reads (the row is locked for it). */
    private const array COLUMNS = ['id', 'pin_hash', 'pin_failed_attempts', 'pin_lock_level', 'pin_locked_until'];

    public function __construct(private readonly CacheFactory $cache) {}

    /**
     * @param  string  $field  the request field that held the PIN (for the 422 `errors`)
     *
     * @throws ApiException
     */
    public function handle(FamilyMember $owner, string $pin, ?SharedDevice $sharedDevice = null, string $field = 'pin'): void
    {
        $outcome = DB::transaction(function () use ($owner, $pin): array {
            /** @var FamilyMember $row */
            $row = FamilyMember::query()->whereKey($owner->id)->lockForUpdate()->firstOrFail(self::COLUMNS);

            return $this->evaluate($row, $pin);
        });

        $this->finish($owner, $outcome, $sharedDevice, $field);
    }

    /**
     * Several PINs in order (a family round's players, docs/API.md "Family round"): the owners'
     * rows are locked with one query and checked one by one until the first that is not right;
     * that one answers exactly like handle() (same lockout, no per-device limit), plus
     * `member_id` (the PIN owner) in the body. A null `pin` (not sent) is never counted as a wrong
     * try: 429 `pin_locked` while the owner is locked, else 422 `pin_incorrect` with the unchanged
     * `attempts_left`. A fixed number of queries when every PIN is right and no lockout count
     * needs a reset.
     *
     * @param  list<array{owner: FamilyMember, pin: string|null, field: string}>  $checks
     *
     * @throws ApiException
     */
    public function handleMany(array $checks): void
    {
        if ($checks === []) {
            return;
        }

        /** @var array{0: array<int, array{result: string, seconds: int, attempts_left: int, row: array<string, mixed>}>, 1: int|null} $checked */
        $checked = DB::transaction(function () use ($checks): array {
            $rows = FamilyMember::query()
                ->whereIn('id', array_map(fn (array $check): int => $check['owner']->id, $checks))
                ->lockForUpdate()
                ->get(self::COLUMNS)
                ->keyBy('id');
            $outcomes = [];

            foreach ($checks as $index => $check) {
                /** @var FamilyMember $row */
                $row = $rows->get($check['owner']->id) ?? throw ApiException::notFound();
                $outcomes[$index] = $this->evaluate($row, $check['pin']);

                if ($outcomes[$index]['result'] !== 'ok') {
                    return [$outcomes, $index];
                }
            }

            return [$outcomes, null];
        });

        [$outcomes, $failed] = $checked;

        foreach ($outcomes as $index => $outcome) {
            if ($index !== $failed) {
                self::sync($checks[$index]['owner'], $outcome);
            }
        }

        if ($failed === null) {
            return;
        }

        $check = $checks[$failed];

        try {
            $this->finish($check['owner'], $outcomes[$failed], null, $check['field']);
        } catch (ApiException $exception) {
            throw $exception->withExtra(['member_id' => $check['owner']->id]);
        }
    }

    /**
     * The check on the locked row (writes the lockout columns when they change). `setup`: the
     * member has no PIN. `missing`: no PIN was sent (nothing written, not counted).
     *
     * @return array{result: 'ok'|'locked'|'setup'|'missing'|'wrong'|'lock_started', seconds: int, attempts_left: int, row: array<string, mixed>}
     */
    private function evaluate(FamilyMember $row, ?string $pin): array
    {
        $lockedUntil = $row->pinLockedUntil();

        if ($lockedUntil !== null) {
            return ['result' => 'locked', 'seconds' => self::secondsUntil($lockedUntil->getTimestamp()), 'attempts_left' => 0, 'row' => []];
        }

        if ($row->pin_hash === null) {
            return ['result' => 'setup', 'seconds' => 0, 'attempts_left' => 0, 'row' => []];
        }

        if ($pin === null) {
            return ['result' => 'missing', 'seconds' => 0, 'attempts_left' => max(1, self::ATTEMPTS - $row->pin_failed_attempts), 'row' => []];
        }

        if (Hash::check($pin, $row->pin_hash)) {
            $changes = self::resetColumns();

            if ($row->pin_failed_attempts !== 0 || $row->pin_lock_level !== 0 || $row->pin_locked_until !== null) {
                $row->forceFill($changes)->save();
            }

            return ['result' => 'ok', 'seconds' => 0, 'attempts_left' => self::ATTEMPTS, 'row' => $changes];
        }

        $failures = $row->pin_failed_attempts + 1;

        if ($failures < self::ATTEMPTS) {
            $changes = ['pin_failed_attempts' => $failures];
            $row->forceFill($changes)->save();

            return ['result' => 'wrong', 'seconds' => 0, 'attempts_left' => self::ATTEMPTS - $failures, 'row' => $changes];
        }

        $level = $row->pin_lock_level + 1;
        $minutes = self::LOCK_MINUTES[min($level, count(self::LOCK_MINUTES)) - 1];
        $changes = ['pin_failed_attempts' => 0, 'pin_lock_level' => $level, 'pin_locked_until' => now()->addMinutes($minutes)];
        $row->forceFill($changes)->save();

        return ['result' => 'lock_started', 'seconds' => $minutes * 60, 'attempts_left' => 0, 'row' => $changes];
    }

    /**
     * Keeps the caller's copy in step without another query.
     *
     * @param  array{row: array<string, mixed>}  $outcome
     */
    private static function sync(FamilyMember $owner, array $outcome): void
    {
        $owner->forceFill($outcome['row'])->syncOriginalAttributes(array_keys($outcome['row']));
    }

    /**
     * Answers an outcome: nothing when right, else the error (and the per-device count).
     *
     * @param  array{result: string, seconds: int, attempts_left: int, row: array<string, mixed>}  $outcome
     *
     * @throws ApiException
     */
    private function finish(FamilyMember $owner, array $outcome, ?SharedDevice $sharedDevice, string $field): void
    {
        self::sync($owner, $outcome);

        if ($outcome['result'] === 'setup') {
            throw ApiException::pinSetupRequired();
        }

        if ($outcome['result'] === 'ok') {
            return;
        }

        if ($outcome['result'] === 'locked') {
            throw ApiException::pinLocked($outcome['seconds']);
        }

        if ($outcome['result'] === 'missing') {
            throw ApiException::pinIncorrect($outcome['attempts_left'], $field);
        }

        if ($outcome['result'] === 'lock_started') {
            Log::notice('Profile PIN lockout started', ['member_id' => $owner->id, 'seconds' => $outcome['seconds']]);
        }

        $deviceLock = $sharedDevice !== null ? $this->recordDeviceFailure($sharedDevice) : 0;
        $retryAfter = max($outcome['seconds'], $deviceLock);

        if ($retryAfter > 0) {
            throw ApiException::pinLocked($retryAfter);
        }

        throw ApiException::pinIncorrect($outcome['attempts_left'], $field);
    }

    /**
     * 429 `pin_locked` while this shared device's switching is locked (30 wrong PINs within 1 h).
     */
    public function ensureDeviceAllowed(SharedDevice $sharedDevice): void
    {
        $until = $this->store()->get(self::PREFIX.$sharedDevice->id.':lock');
        $retryAfter = is_numeric($until) ? self::secondsUntil((int) $until) : 0;

        if ($retryAfter > 0) {
            throw ApiException::pinLocked($retryAfter);
        }
    }

    /**
     * Member columns that clear the PIN lockout (a right PIN, or an admin setting/clearing it).
     *
     * @return array{pin_failed_attempts: int, pin_lock_level: int, pin_locked_until: null}
     */
    public static function resetColumns(): array
    {
        return ['pin_failed_attempts' => 0, 'pin_lock_level' => 0, 'pin_locked_until' => null];
    }

    /**
     * Counts a wrong PIN on the device in a 1 h window from the first one; the 30th locks the
     * device's switching for 15 min and starts a new window.
     *
     * @return int lock seconds started, 0 for none
     */
    private function recordDeviceFailure(SharedDevice $sharedDevice): int
    {
        $store = $this->store();
        $key = self::PREFIX.$sharedDevice->id;

        $store->add($key.':n', 0, self::DEVICE_WINDOW_SECONDS);
        $failures = (int) $store->increment($key.':n');

        if ($failures === 1) {
            // The window may have expired between add() and increment(): never keep a counter forever.
            $store->touch($key.':n', self::DEVICE_WINDOW_SECONDS);
        }

        if ($failures < self::DEVICE_ATTEMPTS) {
            return 0;
        }

        $store->forget($key.':n');
        $store->put($key.':lock', now()->getTimestamp() + self::DEVICE_LOCK_SECONDS, self::DEVICE_LOCK_SECONDS);
        Log::notice('Shared device PIN lockout started', ['shared_device_id' => $sharedDevice->id, 'seconds' => self::DEVICE_LOCK_SECONDS]);

        return self::DEVICE_LOCK_SECONDS;
    }

    private static function secondsUntil(int $timestamp): int
    {
        return max(0, $timestamp - now()->getTimestamp());
    }

    private function store(): Repository
    {
        $store = config('auth.lockout.store');

        return $this->cache->store(is_string($store) && $store !== '' ? $store : null);
    }
}

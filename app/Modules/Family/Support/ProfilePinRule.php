<?php

namespace App\Modules\Family\Support;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A new profile PIN (docs/API.md "Shared devices and profile PINs" → "Profile PINs"): 4–8 digits,
 * not all the same digit (`0000`) and not a straight run up or down (`1234`, `987654`, `0123`).
 */
class ProfilePinRule implements ValidationRule
{
    public const int MIN_LENGTH = 4;

    public const int MAX_LENGTH = 8;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || preg_match('/^[0-9]{'.self::MIN_LENGTH.','.self::MAX_LENGTH.'}$/', $value) !== 1) {
            $fail('The PIN must be 4 to 8 digits.');

            return;
        }

        if (self::isTooEasy($value)) {
            $fail('Choose a PIN that is harder to guess (not the same digit again and again, and not a run like 1234).');
        }
    }

    /**
     * All the same digit, or every digit one more (or one less) than the one before.
     */
    public static function isTooEasy(string $pin): bool
    {
        $digits = array_map('intval', str_split($pin));
        $steps = [];

        for ($i = 1, $count = count($digits); $i < $count; $i++) {
            $steps[] = $digits[$i] - $digits[$i - 1];
        }

        $unique = array_unique($steps);

        return count($unique) === 1 && in_array(reset($unique), [0, 1, -1], true);
    }
}

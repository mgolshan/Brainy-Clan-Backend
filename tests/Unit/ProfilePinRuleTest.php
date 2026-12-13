<?php

use App\Modules\Family\Support\ProfilePinRule;
use Illuminate\Support\Facades\Validator;

/**
 * Profile PIN format (docs/API.md "Shared devices and profile PINs" → "Profile PINs").
 */
function pinPasses(mixed $pin): bool
{
    return Validator::make(['pin' => $pin], ['pin' => [new ProfilePinRule]])->passes();
}

it('accepts 4 to 8 digit PINs that are not easy to guess', function (string $pin) {
    expect(pinPasses($pin))->toBeTrue();
})->with(['2580', '1357', '0429', '1212', '13579', '864213', '2468013', '90817263', '8901', '1243', '0002', '5310', '12345670']);

it('rejects PINs that are not 4 to 8 digits', function (mixed $pin) {
    expect(pinPasses($pin))->toBeFalse();
})->with(['123', '123456789', '12a4', ' 2580', '2580 ', '25-80', '٢٥٨٠', '25.8', 2580, [['2580']]]);

it('rejects the same digit again and again', function (string $pin) {
    expect(pinPasses($pin))->toBeFalse()
        ->and(ProfilePinRule::isTooEasy($pin))->toBeTrue();
})->with(['0000', '1111', '777777', '99999999']);

it('rejects straight runs up or down', function (string $pin) {
    expect(pinPasses($pin))->toBeFalse()
        ->and(ProfilePinRule::isTooEasy($pin))->toBeTrue();
})->with(['1234', '0123', '6789', '12345678', '9876', '987654', '3210', '43210']);

it('gives a plain message for each kind of mistake', function () {
    $format = Validator::make(['pin' => '12a4'], ['pin' => [new ProfilePinRule]]);
    $easy = Validator::make(['pin' => '1234'], ['pin' => [new ProfilePinRule]]);

    expect($format->errors()->first('pin'))->toBe('The PIN must be 4 to 8 digits.')
        ->and($easy->errors()->first('pin'))->toContain('harder to guess');
});

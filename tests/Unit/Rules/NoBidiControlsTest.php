<?php

use App\Rules\NoBidiControls;
use Illuminate\Support\Facades\Validator;

function passesNoBidiControls(mixed $value): bool
{
    return Validator::make(['name' => $value], ['name' => [new NoBidiControls]])->passes();
}

it('refuses each direction control', function (string $codepoint): void {
    $name = 'web-'.mb_chr(hexdec($codepoint)).'01';

    $validator = Validator::make(['name' => $name], ['name' => [new NoBidiControls]]);

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->first('name'))
        ->toBe('The name can’t contain characters that change text direction (U+202A to U+202E and U+2066 to U+2069).');
})->with(['202A', '202B', '202C', '202D', '202E', '2066', '2067', '2068', '2069']);

it('accepts names in any script', function (string $name): void {
    expect(passesNoBidiControls($name))->toBeTrue();
})->with([
    'Arabic' => 'خادم الويب 2',
    'Hebrew' => 'שרת ראשי',
    'mixed' => 'web-01 خادم',
    'accents' => 'ui-states-ünï',
    'emoji' => 'db 🚀',
    // Not one of the controls: a mark can't reverse the text after it.
    'right-to-left mark' => "web\u{200F}01",
]);

it('leaves anything but a string to the other rules', function (mixed $value): void {
    expect(passesNoBidiControls($value))->toBeTrue();
})->with([
    'null' => [null],
    'integer' => [42],
    'array' => [['a']],
]);

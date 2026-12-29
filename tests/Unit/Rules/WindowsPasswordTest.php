<?php

use App\Rules\WindowsPassword;
use Illuminate\Support\Facades\Validator;

function windowsPasswordErrors(string $password): array
{
    return Validator::make(
        ['password' => $password],
        ['password' => [new WindowsPassword]],
    )->errors()->get('password');
}

it('accepts passwords Windows and the cloud-config both take', function (string $password): void {
    expect(windowsPasswordErrors($password))->toBeEmpty();
})->with([
    'four classes' => 'Correct-Horse-9!',
    'three classes, no symbol' => 'CorrectHorse9',
    'three classes, no digit' => 'Correct-Horse!',
    'a colon not followed by a space' => 'Horse:Battery9',
    'a hash after a space' => 'Horse #Battery9',
    'a symbol after the first character' => 'H!orse-Battery9',
    'a space inside' => 'Correct Horse 9',
    'the longest' => 'Aa1'.str_repeat('x', WindowsPassword::MAX_LENGTH - 3),
]);

it('rejects passwords Windows refuses', function (string $password, string $message): void {
    expect(windowsPasswordErrors($password))->toBe([$message]);
})->with([
    'the account name' => ['MyAdministrator-9', "Can't contain the account name Administrator"],
    'the account name in another case' => ['xADMINISTRATORx-9', "Can't contain the account name Administrator"],
    'two classes' => ['correcthorse99', 'Must have three of these: an uppercase letter, a lowercase letter, a number, a symbol'],
    // A space isn't one of Windows' symbols.
    'a space as the only symbol' => ['correct horse 99', 'Must have three of these: an uppercase letter, a lowercase letter, a number, a symbol'],
    'too long' => ['Aa1'.str_repeat('x', WindowsPassword::MAX_LENGTH - 2), 'Must be at most 127 characters on Windows'],
]);

it('rejects characters that do not survive the trip to the guest', function (string $password, string $message): void {
    expect(windowsPasswordErrors($password))->toBe([$message]);
})->with([
    // Can't be typed at the console, and PVE's base64 call for the agent dies on it.
    'a non-ASCII letter' => ['Pässwort-Horse9', 'Must use only characters on a US keyboard'],
    'a control character' => ["Correct\tHorse9", 'Must use only characters on a US keyboard'],
    // PVE trims config values when it reads them back.
    'a leading space' => [' Correct-Horse9', "Can't start or end with a space"],
    'a trailing space' => ['Correct-Horse9 ', "Can't start or end with a space"],
]);

it('rejects passwords that break the cloud-config they are written into', function (string $password, string $message): void {
    expect(windowsPasswordErrors($password))->toBe([$message]);
})->with([
    'a leading exclamation mark' => ['!Correct-Horse9', "Can't start with any of these on Windows: - ? : , [ ] { } # & * ! | > ' \" % @ `"],
    'a leading quote' => ['"Correct-Horse9', "Can't start with any of these on Windows: - ? : , [ ] { } # & * ! | > ' \" % @ `"],
    'a leading bracket' => ['[Correct-Horse9', "Can't start with any of these on Windows: - ? : , [ ] { } # & * ! | > ' \" % @ `"],
    'a leading ampersand' => ['&Correct-Horse9', "Can't start with any of these on Windows: - ? : , [ ] { } # & * ! | > ' \" % @ `"],
    'a colon and a space' => ['Correct: Horse9', "Can't end with a colon or have a space after one on Windows"],
    'a trailing colon' => ['Correct-Horse9:', "Can't end with a colon or have a space after one on Windows"],
]);

<?php

use App\Http\Requests\Admin\Servers\StoreServerRequest;
use App\Http\Requests\Client\Servers\Settings\ReinstallServerRequest;
use App\Http\Requests\Client\Servers\Settings\UpdateAuthSettingsRequest;
use App\Rules\Password;
use Illuminate\Support\Facades\Validator;

it('takes any symbol, and needs each kind of character', function (string $password, bool $passes): void {
    $validator = Validator::make(['password' => $password], ['password' => Password::rules()]);

    expect($validator->passes())->toBe($passes);
})->with([
    'a listed symbol' => ['Correct9!', true],
    'a hyphen' => ['Correct-9', true],
    'an underscore' => ['Correct_9', true],
    'a slash' => ['Correct/9', true],
    'no symbol' => ['Correct99', false],
    'a space is not one' => ['Correct 9', false],
    'no uppercase letter' => ['correct-9', false],
    'no lowercase letter' => ['CORRECT-9', false],
    'no number' => ['Correct-horse', false],
    'too short' => ['Corr-9a', false],
    'not on a US keyboard' => ['Correct-9ü', false],
    'too long' => ['Correct-9'.str_repeat('a', 183), false],
]);

it('is the one rule for a new server, a rebuild and a change', function (string $request): void {
    expect(file_get_contents((new ReflectionClass($request))->getFileName()))->toContain('...Password::rules()');
})->with([StoreServerRequest::class, ReinstallServerRequest::class, UpdateAuthSettingsRequest::class]);

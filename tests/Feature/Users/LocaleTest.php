<?php

use App\Models\User;
use App\Services\Api\CreateAccountTokenService;
use App\Support\Locales;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    // What the request ended up in. Under /api, out of the SPA's catch-all route.
    Route::middleware('web')->get('/api/__locale', fn () => app()->getLocale());
    Route::middleware('api')->get('/api/__api-locale', fn () => app()->getLocale());

    config(['app.debug' => true, 'app.default_locale' => 'en']);
});

it('serves a guest the first browser language the panel has', function () {
    $this->get('/api/__locale', ['Accept-Language' => 'de-AT,de;q=0.9,en-GB;q=0.8'])
        ->assertContent('en');
});

it('matches the browser language exactly before trying its base language', function () {
    $this->get('/api/__locale', ['Accept-Language' => 'en-XA,en;q=0.5'])->assertContent('en_XA');
});

it('falls back to English when APP_LOCALE is a language that does not ship', function () {
    config(['app.default_locale' => 'de']);

    $this->get('/api/__locale', ['Accept-Language' => 'fr'])->assertContent('en');
});

it('serves a signed-in person the language they picked', function () {
    $user = User::factory()->create(['locale' => Locales::PSEUDO]);

    $this->actingAs($user)
        ->get('/api/__locale', ['Accept-Language' => 'en-US'])
        ->assertContent('en_XA');
});

it('ignores a picked language that is no longer offered', function () {
    config(['app.debug' => false]);
    $user = User::factory()->create(['locale' => Locales::PSEUDO]);

    $this->actingAs($user)->get('/api/__locale')->assertContent('en');
});

it('answers token requests in English whatever the owner picked', function () {
    $user = User::factory()->create(['locale' => Locales::PSEUDO]);
    $token = app(CreateAccountTokenService::class)->handle($user, 'cli', ['servers:read'])->plainTextToken;

    $this->withToken($token)->get('/api/__locale', ['Accept-Language' => 'en-XA'])->assertContent('en');
    $this->withToken($token)->get('/api/__api-locale', ['Accept-Language' => 'en-XA'])->assertContent('en');
});

it('saves the language an account picks', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->patchJson('/api/client/account/locale', ['locale' => Locales::PSEUDO])
        ->assertOk()
        ->assertJsonPath('data.locale', Locales::PSEUDO);

    expect($user->fresh()->locale)->toBe(Locales::PSEUDO)
        ->and($user->fresh()->preferredLocale())->toBe('en_XA');

    $this->actingAs($user)
        ->patchJson('/api/client/account/locale', ['locale' => null])
        ->assertOk()
        ->assertJsonPath('data.locale', null);

    expect($user->fresh()->preferredLocale())->toBe('en');
});

it('refuses a language the panel does not offer', function (string $locale, bool $debug) {
    config(['app.debug' => $debug]);
    $user = User::factory()->create();

    $this->actingAs($user)
        ->patchJson('/api/client/account/locale', ['locale' => $locale])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('locale');
})->with([
    'not shipped' => ['fr', true],
    'pseudo-locale outside debug mode' => [Locales::PSEUDO, false],
]);

it('keeps the language off a token', function () {
    $user = User::factory()->create();
    $token = app(CreateAccountTokenService::class)->handle($user, 'cli', ['servers:read'])->plainTextToken;

    $this->withToken($token)
        ->patchJson('/api/client/account/locale', ['locale' => Locales::PSEUDO])
        ->assertForbidden();
});

it('has a frontend catalog for every language it offers', function () {
    foreach ([...Locales::SHIPPED, Locales::PSEUDO] as $locale) {
        expect(resource_path("locales/{$locale}/messages.po"))->toBeFile();
    }
});

it('serves the page in the language it picked', function () {
    $user = User::factory()->create(['locale' => Locales::PSEUDO]);

    $this->actingAs($user)->get('/account')->assertSee('<html lang="en-XA">', escape: false);
});

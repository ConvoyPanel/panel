<?php

use App\Models\User;
use App\Services\Api\CreateAccountTokenService;
use App\Support\Locales;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Route;

beforeEach(function (): void {
    // What the request ended up in. Under /api, out of the SPA's catch-all route.
    Route::middleware('web')->get('/api/__locale', fn () => app()->getLocale());
    Route::middleware('api')->get('/api/__api-locale', fn () => app()->getLocale());

    config(['app.debug' => true, 'app.default_locale' => 'en']);
});

it('serves a guest the first browser language the panel has', function (): void {
    $this->get('/api/__locale', ['Accept-Language' => 'fr,de-AT;q=0.9,en-GB;q=0.8'])
        ->assertContent('de');
});

it('matches the browser language exactly before trying its base language', function (): void {
    $this->get('/api/__locale', ['Accept-Language' => 'en-XA,en;q=0.5'])->assertContent('en_XA');
});

it('falls back to English when APP_LOCALE is a language that does not ship', function (): void {
    config(['app.default_locale' => 'pt-BR']);

    $this->get('/api/__locale', ['Accept-Language' => 'fr'])->assertContent('en');
});

it('falls back to APP_LOCALE when the browser asks for a language that does not ship', function (): void {
    config(['app.default_locale' => 'zh_TW']);

    $this->get('/api/__locale', ['Accept-Language' => 'fr'])->assertContent('zh_TW');
});

it('serves a signed-in person the language they picked', function (): void {
    $user = User::factory()->create(['locale' => Locales::PSEUDO]);

    $this->actingAs($user)
        ->get('/api/__locale', ['Accept-Language' => 'en-US'])
        ->assertContent('en_XA');
});

it('ignores a picked language that is no longer offered', function (): void {
    config(['app.debug' => false]);
    $user = User::factory()->create(['locale' => Locales::PSEUDO]);

    $this->actingAs($user)->get('/api/__locale')->assertContent('en');
});

it('answers token requests in English whatever the owner picked', function (): void {
    $user = User::factory()->create(['locale' => Locales::PSEUDO]);
    $token = app(CreateAccountTokenService::class)->handle($user, 'cli', ['servers:read'])->plainTextToken;

    $this->withToken($token)->get('/api/__locale', ['Accept-Language' => 'en-XA'])->assertContent('en');
    $this->withToken($token)->get('/api/__api-locale', ['Accept-Language' => 'en-XA'])->assertContent('en');
});

it('saves the language an account picks', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->patchJson('/api/client/v1/account/locale', ['locale' => Locales::PSEUDO])
        ->assertOk()
        ->assertJsonPath('data.locale', Locales::PSEUDO);

    expect($user->fresh()->locale)->toBe(Locales::PSEUDO)
        ->and($user->fresh()->preferredLocale())->toBe('en_XA');

    $this->actingAs($user)
        ->patchJson('/api/client/v1/account/locale', ['locale' => null])
        ->assertOk()
        ->assertJsonPath('data.locale', null);

    expect($user->fresh()->preferredLocale())->toBe('en');
});

it('refuses a language the panel does not offer', function (string $locale, bool $debug): void {
    config(['app.debug' => $debug]);
    $user = User::factory()->create();

    $this->actingAs($user)
        ->patchJson('/api/client/v1/account/locale', ['locale' => $locale])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('locale');
})->with([
    'not shipped' => ['fr', true],
    'pseudo-locale outside debug mode' => [Locales::PSEUDO, false],
]);

it('keeps the language off a token', function (): void {
    $user = User::factory()->create();
    $token = app(CreateAccountTokenService::class)->handle($user, 'cli', ['servers:read'])->plainTextToken;

    $this->withToken($token)
        ->patchJson('/api/client/v1/account/locale', ['locale' => Locales::PSEUDO])
        ->assertForbidden();
});

it('has a frontend catalog for every language it offers', function (): void {
    foreach ([...Locales::SHIPPED, Locales::PSEUDO] as $locale) {
        expect(resource_path("locales/{$locale}/messages.po"))->toBeFile();
    }
});

it('has the server text for every language it offers, with nothing left over', function (string $locale): void {
    $laravel = Locales::toLaravel($locale);
    $placeholders = function (string $text) {
        preg_match_all('/:[a-z_]+/i', $text, $matches);

        return collect($matches[0])->unique()->sort()->values()->all();
    };

    $english = json_decode(file_get_contents(lang_path('en.json')), true, flags: JSON_THROW_ON_ERROR);
    $messages = json_decode(file_get_contents(lang_path("{$laravel}.json")), true, flags: JSON_THROW_ON_ERROR);

    // A message without a translation yet shows in English. One that's no longer in the code is
    // dead weight, and one that lost a placeholder drops a name from the sentence.
    expect(array_diff_key($messages, $english))->toBe([]);

    foreach ($messages as $source => $translation) {
        expect($placeholders($translation))->toBe($placeholders($source), $translation);
    }

    foreach (['auth', 'exceptions', 'pagination', 'passwords', 'validation'] as $group) {
        $lines = Arr::except(Arr::dot(require lang_path("{$laravel}/{$group}.php")), ['custom']);
        $source = Arr::dot(require lang_path("en/{$group}.php"));

        foreach (Arr::except($source, ['custom.attribute-name.rule-name', 'attributes']) as $key => $line) {
            expect($lines)->toHaveKey($key)
                ->and($placeholders($lines[$key]))->toBe($placeholders($line), "{$group}.{$key}");
        }
    }
})->with(array_values(array_diff(Locales::SHIPPED, [Locales::SOURCE])));

it('picks a Chinese by its script', function (string $header, string $locale): void {
    $this->get('/api/__locale', ['Accept-Language' => $header])->assertContent($locale);
})->with([
    ['zh-CN,zh;q=0.9', 'zh_CN'],
    ['zh', 'zh_CN'],
    ['zh-Hans-HK', 'zh_CN'],
    ['zh-TW,zh;q=0.9', 'zh_TW'],
    ['zh-HK', 'zh_TW'],
    ['zh-Hant', 'zh_TW'],
]);

it('serves the page in the language it picked', function (): void {
    $user = User::factory()->create(['locale' => Locales::PSEUDO]);

    $this->actingAs($user)->get('/account')->assertSee('<html lang="en-XA">', escape: false);
});

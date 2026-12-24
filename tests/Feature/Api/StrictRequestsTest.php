<?php

use App\Models\User;
use App\Services\Api\CreateApplicationTokenService;
use App\Support\Api\UnknownFields;

/*
 * What a program sends by mistake is refused, instead of being ignored.
 */

beforeEach(function () {
    $this->token = app(CreateApplicationTokenService::class)->handle(null, 'strict')->plainTextToken;
    $this->withToken($this->token);
});

describe('filters', function () {
    it('refuses an empty one rather than listing everything', function (string $query, string $field) {
        User::factory()->count(2)->create();

        $this->getJson("/api/application/v1/{$query}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);
    })->with([
        ['users?filter[external_id]=', 'filter.external_id'],
        ['users?filter[external_id]=%20', 'filter.external_id'],
        ['users?filter[email]=,', 'filter.email'],
        ['users?filter[id][]=', 'filter.id'],
        ['servers?filter[external_id]=', 'filter.external_id'],
        ['servers?filter[*]=', 'filter.*'],
        ['users?filter=', 'filter'],
        ['users?filter=someone@example.com', 'filter'],
    ]);

    it('refuses an empty one from the panel too', function () {
        $this->flushHeaders()->actingAs(admin())
            ->getJson('/api/admin/users?filter[external_id]=')
            ->assertUnprocessable();
    });

    it('takes an empty one that means none', function () {
        $this->getJson('/api/application/v1/nodes?filter[relay_id]=')->assertOk();
    });

    it('keeps 0 as a value', function () {
        $this->getJson('/api/application/v1/users?filter[external_id]=0')
            ->assertOk()
            ->assertJsonPath('pagination.total', 0);
    });

    it('refuses filters and sorts a list never reads', function () {
        $this->getJson('/api/application/v1/webhooks?filter[url]=x')->assertUnprocessable();
        $this->getJson('/api/application/v1/server-presets?sort=shoe_size')->assertUnprocessable();
    });
});

it('refuses a list parameter it does not know', function () {
    $this->getJson('/api/application/v1/users?external_id=whmcs-1&perpage=5')
        ->assertUnprocessable()
        ->assertJsonPath('code', 'unknown_parameter')
        ->assertJsonValidationErrors(['external_id', 'perpage']);

    // A bookmark in the panel can carry one that's gone.
    $this->flushHeaders()->actingAs(admin())
        ->getJson('/api/admin/users?tab=all')
        ->assertOk();
});

it('refuses a page that is not a number', function (string $query, string $field) {
    $this->getJson("/api/application/v1/users?{$query}")->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([['per_page=abc', 'per_page'], ['page=next', 'page'], ['page[]=1', 'page']]);

it('refuses fields the endpoint does not take', function () {
    $body = ['name' => 'Ada', 'email' => 'ada@example.com', 'externalId' => 'whmcs-1', 'password' => 'correct horse battery staple'];

    $this->postJson('/api/application/v1/users', $body)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'unknown_parameter')
        ->assertJsonPath('message', "This endpoint doesn't take externalId.")
        ->assertJsonValidationErrors('externalId');
    expect(User::query()->where('email', 'ada@example.com')->exists())->toBeFalse();

    $this->flushHeaders()->actingAs(admin())
        ->postJson('/api/admin/users', $body)
        ->assertCreated();
});

it('tells an unknown field from one a rule covers', function (array $input, array $rules, array $unknown) {
    expect(app(UnknownFields::class)->in($input, $rules))->toBe($unknown);
})->with([
    'nested' => [['limits' => ['cpu' => 1, 'ram' => 2]], ['limits' => 'array', 'limits.cpu' => 'integer'], ['limits.ram']],
    'in a list' => [['disks' => [['size' => 1], ['sise' => 1]]], ['disks.*.size' => 'integer'], ['disks.1.sise']],
    'an object judged by its own rule' => [['hardware' => ['cores' => 2]], ['hardware' => 'array'], []],
    'a confirmation' => [['password' => 'a', 'password_confirmation' => 'a'], ['password' => 'confirmed'], []],
    'a list of values' => [['ids' => [1, 2]], ['ids' => 'array', 'ids.*' => 'integer'], []],
    'an empty object' => [['settings' => []], ['settings.cpu' => 'integer'], []],
]);

describe('a body it cannot read', function () {
    it('says so', function (string $type, string $body, int $status, string $code) {
        $this->call('POST', '/api/application/v1/users', server: [
            'CONTENT_TYPE' => $type, 'HTTP_AUTHORIZATION' => "Bearer {$this->token}",
        ], content: $body)->assertStatus($status)->assertJsonPath('code', $code);
    })->with([
        'broken JSON' => ['application/json', '{"name": "Ada",}', 400, 'invalid_json'],
        'XML' => ['application/xml', '<user/>', 415, 'unsupported_media_type'],
        'text' => ['text/plain; charset=utf-8', '{"name": "Ada"}', 415, 'unsupported_media_type'],
    ]);

    it('takes an empty one', function () {
        $this->call('GET', '/api/application/v1/users', server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => "Bearer {$this->token}",
        ])->assertOk();
    });

    it('refuses a NUL character', function () {
        $this->postJson('/api/application/v1/users', ['name' => "Ada\0Lovelace", 'email' => 'ada@example.com'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name');
    });
});

it('changes a user by the fields that change', function (string $method) {
    $user = User::factory()->create(['name' => 'Ada', 'email' => 'ada@example.com', 'external_id' => 'whmcs-1']);

    $this->json($method, "/api/application/v1/users/{$user->id}", ['external_id' => 'whmcs-2'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Ada')
        ->assertJsonPath('data.external_id', 'whmcs-2');
    $this->json($method, "/api/application/v1/users/{$user->id}", ['name' => ''])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('name');

    expect($user->fresh())->name->toBe('Ada')->email->toBe('ada@example.com');
})->with(['PUT', 'PATCH']);

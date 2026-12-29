<?php

use App\Http\Middleware\RefuseIgnoredListParameters;
use App\Http\Middleware\RefuseMalformedInput;
use App\Models\BackupPolicy;
use App\Models\FirewallPolicy;
use App\Models\Node;
use App\Models\Server;
use App\Models\User;
use App\Services\Api\CreateApplicationTokenService;
use App\Support\Api\UnknownFields;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\OpenApiDocument;

/*
 * What a program sends by mistake is refused, instead of being ignored.
 */

beforeEach(function (): void {
    $this->token = app(CreateApplicationTokenService::class)->handle(null, 'strict')->plainTextToken;
    $this->withToken($this->token);
});

describe('filters', function (): void {
    it('refuses an empty one rather than listing everything', function (string $query, string $field): void {
        User::factory()->count(2)->create();

        $this->getJson("/api/application/v1/{$query}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);
    })->with([
        ['users?filter[external_id]=', 'filter.external_id'],
        ['users?filter[external_id]=%20', 'filter.external_id'],
        ['servers?filter[tags]=,', 'filter.tags'],
        ['users?filter[id][]=', 'filter.id'],
        ['servers?filter[external_id]=', 'filter.external_id'],
        ['servers?filter[*]=', 'filter.*'],
        ['users?filter=', 'filter'],
        ['users?filter=someone@example.com', 'filter'],
    ]);

    it('refuses an empty one from the panel too', function (): void {
        $this->flushHeaders()->actingAs(admin())
            ->getJson('/api/admin/users?filter[external_id]=')
            ->assertUnprocessable();
    });

    it('takes an empty one that means none', function (): void {
        $this->getJson('/api/application/v1/nodes?filter[relay_id]=')->assertOk();
    });

    it('keeps 0 as a value', function (): void {
        $this->getJson('/api/application/v1/users?filter[external_id]=0')
            ->assertOk()
            ->assertJsonPath('pagination.total', 0);
    });

    it('refuses filters and sorts a list never reads', function (): void {
        $this->getJson('/api/application/v1/webhooks?filter[url]=x')->assertUnprocessable();
        $this->getJson('/api/application/v1/server-presets?sort=shoe_size')->assertUnprocessable();
    });
});

describe('policies', function (): void {
    it('takes a node that exists, and refuses any other filter or sort', function (string $list, string $class): void {
        $node = Node::factory()->create(['tags' => ['fra']]);
        $everywhere = $class::factory()->create(['applies_to_all_nodes' => true]);
        $class::factory()->create(['applies_to_all_nodes' => false, 'node_tags' => ['ams']]);

        $this->getJson("/api/application/v1/{$list}?filter[node_id]={$node->id}")
            ->assertOk()
            ->assertJsonPath('data.*.uuid', [$everywhere->uuid]);

        foreach (['abc', 'true', '', "{$node->id},{$node->id}", $node->id + 1, '99999999999999999999'] as $wrong) {
            $this->getJson("/api/application/v1/{$list}?filter[node_id]={$wrong}")
                ->assertUnprocessable()
                ->assertJsonPath('code', 'validation_failed')
                ->assertJsonValidationErrors('filter.node_id');
        }

        foreach (['filter[nod]=1' => 'filter.nod', 'sort=name' => 'sort', 'node=1' => 'node'] as $unknown => $name) {
            $this->getJson("/api/application/v1/{$list}?{$unknown}")
                ->assertUnprocessable()
                ->assertJsonPath('code', 'unknown_parameter')
                ->assertJsonPath("errors.{$name}", fn () => true);
        }
    })->with([
        ['firewall-policies', FirewallPolicy::class],
        ['backup-policies', BackupPolicy::class],
    ]);
});

it('looks after the endpoints that read no filter at all', function (): void {
    [, , $server] = createServerModel();
    $disks = "/servers/{$server->uuid}/disks";

    $this->getJson("/api/application/v1{$disks}?filter[interface]=scsi1&sort=size")
        ->assertUnprocessable()
        ->assertJsonPath('code', 'unknown_parameter')
        ->assertJsonPath('errors', fn (array $errors) => array_keys($errors) === ['filter.interface', 'sort']);
    $this->getJson("/api/application/v1{$disks}?filter=scsi1")->assertUnprocessable();
    $this->getJson("/api/application/v1{$disks}")->assertOk();

    // The panel keeps an old bookmark working.
    $this->flushHeaders()->actingAs(admin())->getJson("/api/admin{$disks}?sort=size")->assertOk();

    $unguarded = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route) => Str::startsWith($route->uri(), ['api/application/v1/', 'api/client/v1/']) && in_array('GET', $route->methods(), true))
        ->reject(fn (RoutingRoute $route) => in_array(RefuseIgnoredListParameters::class, $route->gatherMiddleware(), true))
        ->map(fn (RoutingRoute $route) => $route->uri());
    expect($unguarded->all())->toBe([]);
});

it('refuses a list parameter it does not know', function (): void {
    $this->getJson('/api/application/v1/users?external_id=whmcs-1&perpage=5')
        ->assertUnprocessable()
        ->assertJsonPath('code', 'unknown_parameter')
        ->assertJsonValidationErrors(['external_id', 'perpage']);

    // A bookmark in the panel can carry one that's gone.
    $this->flushHeaders()->actingAs(admin())
        ->getJson('/api/admin/users?tab=all')
        ->assertOk();
});

it('refuses a page that is not a number', function (string $query, string $field): void {
    $this->getJson("/api/application/v1/users?{$query}")->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([['per_page=abc', 'per_page'], ['page=next', 'page'], ['page[]=1', 'page']]);

it('refuses fields the endpoint does not take', function (): void {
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

it('tells an unknown field from one a rule covers', function (array $input, array $rules, array $unknown): void {
    expect(app(UnknownFields::class)->in($input, $rules))->toBe($unknown);
})->with([
    'nested' => [['limits' => ['cpu' => 1, 'ram' => 2]], ['limits' => 'array', 'limits.cpu' => 'integer'], ['limits.ram']],
    'in a list' => [['disks' => [['size' => 1], ['sise' => 1]]], ['disks.*.size' => 'integer'], ['disks.1.sise']],
    'an object judged by its own rule' => [['hardware' => ['cores' => 2]], ['hardware' => 'array'], []],
    'a confirmation' => [['password' => 'a', 'password_confirmation' => 'a'], ['password' => 'confirmed'], []],
    'a list of values' => [['ids' => [1, 2]], ['ids' => 'array', 'ids.*' => 'integer'], []],
    'an empty object' => [['settings' => []], ['settings.cpu' => 'integer'], []],
]);

describe('a write that takes no fields', function (): void {
    it('refuses the ones it gets', function (array $body, string $query): void {
        $user = User::factory()->create(['suspended_at' => now()]);

        $this->postJson("/api/application/v1/users/{$user->id}/unsuspend{$query}", $body)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'unknown_parameter')
            ->assertJsonValidationErrorFor('reason');

        expect($user->fresh()->isSuspended())->toBeTrue();
    })->with([
        'in the body' => [['reason' => 'Paid.'], ''],
        'in the query' => [[], '?reason=paid'],
    ]);

    it('works without them', function (): void {
        $user = User::factory()->create(['suspended_at' => now()]);

        $this->postJson("/api/application/v1/users/{$user->id}/unsuspend")->assertOk();
    });

    it('takes them from the panel, whose pages are changed together with it', function (): void {
        $user = User::factory()->create(['suspended_at' => now()]);

        $this->flushHeaders()->actingAs(admin())
            ->postJson("/api/admin/users/{$user->id}/unsuspend", ['reason' => 'Paid.'])
            ->assertOk();
    });
});

describe('a body it cannot read', function (): void {
    it('says so', function (string $type, string $body, int $status, string $code): void {
        $this->call('POST', '/api/application/v1/users', server: [
            'CONTENT_TYPE' => $type, 'HTTP_AUTHORIZATION' => "Bearer {$this->token}",
        ], content: $body)->assertStatus($status)->assertJsonPath('code', $code);
    })->with([
        'broken JSON' => ['application/json', '{"name": "Ada",}', 400, 'invalid_json'],
        'XML' => ['application/xml', '<user/>', 415, 'unsupported_media_type'],
        'text' => ['text/plain; charset=utf-8', '{"name": "Ada"}', 415, 'unsupported_media_type'],
        'a form' => ['application/x-www-form-urlencoded', 'name=Ada', 415, 'unsupported_media_type'],
        'bytes' => ['application/octet-stream', '{"name": "Ada"}', 415, 'unsupported_media_type'],
    ]);

    it('says so for a form of either API', function (string $type): void {
        [$owner, , $server] = createServerModel();
        $headers = ['CONTENT_TYPE' => $type, 'HTTP_ACCEPT' => 'application/json'];

        $this->call('PATCH', "/api/application/v1/servers/{$server->uuid}", ['name' => 'web-2'], server: $headers)
            ->assertStatus(415)
            ->assertJsonPath('code', 'unsupported_media_type');
        $this->flushHeaders()->actingAs($owner)
            ->call('POST', "/api/client/v1/servers/{$server->uuid}/settings/rename", ['name' => 'web-2'], server: $headers)
            ->assertStatus(415);

        expect($server->fresh()->name)->toBe($server->name);
    })->with(['application/x-www-form-urlencoded', 'multipart/form-data; boundary=x']);

    it('leaves uploads their own types', function (string $path, string $type): void {
        $refusal = fn () => (new RefuseMalformedInput)->handle(
            Request::create("/{$path}", 'PUT', server: ['CONTENT_TYPE' => $type], content: 'bytes'),
            fn () => new Response('read'),
        );

        expect($refusal()->getContent())->toBe('read');
    })->with([
        ['api/application/v1/isos/uploads/7', 'application/octet-stream'],
        ['api/application/v1/images/uploads/7', 'application/octet-stream'],
        ['api/client/v1/account/avatar', 'multipart/form-data; boundary=x'],
    ]);

    it('takes an empty one', function (): void {
        $this->call('GET', '/api/application/v1/users', server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => "Bearer {$this->token}",
        ])->assertOk();
    });

    it('refuses a NUL character', function (): void {
        $this->postJson('/api/application/v1/users', ['name' => "Ada\0Lovelace", 'email' => 'ada@example.com'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name');
    });
});

it('changes a user by the fields that change', function (string $method): void {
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

it('deletes a server from Convoy alone when asked in the address or the body, and refuses what it can\'t read', function (): void {
    Http::fake();
    [, $node, $first] = createServerModel();
    $second = Server::factory()->for($node)->create(['user_id' => $first->user_id, 'storage_id' => $first->storage_id]);
    $url = '/api/application/v1/servers';

    $this->deleteJson("{$url}/{$first->uuid}?no_purge=maybe")->assertJsonValidationErrorFor('no_purge');
    $this->deleteJson("{$url}/{$first->uuid}?nopurge=true")
        ->assertUnprocessable()
        ->assertJsonPath('code', 'unknown_parameter')
        ->assertJsonValidationErrorFor('nopurge');
    expect(Server::query()->count())->toBe(2);

    $this->deleteJson("{$url}/{$first->uuid}?no_purge=true")->assertNoContent();
    $this->deleteJson("{$url}/{$second->uuid}", ['no_purge' => true])->assertNoContent();
    expect(Server::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('describes what a delete takes', function (string $operation, string $flag): void {
    expect(collect(OpenApiDocument::for()->operations()[$operation]['parameters'])->firstWhere('name', $flag))
        ->toMatchArray(['in' => 'query', 'schema' => ['type' => 'boolean']])
        ->description->not->toBeEmpty();
})->with([
    ['DELETE /servers/{server}', 'no_purge'],
    ['DELETE /nodes/{node}', 'force'],
    ['DELETE /nodes/{node}/storages/{storage}', 'delete_backups'],
]);

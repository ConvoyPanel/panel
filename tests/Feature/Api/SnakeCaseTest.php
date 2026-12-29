<?php

use App\Data\Server\OveragePenaltyData;
use App\Data\Server\ServerAddressChangeData;
use App\Models\User;
use App\Services\Api\CreateApplicationTokenService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Spatie\LaravelData\Data;
use Tests\Support\AnswerContract;
use Tests\Support\OpenApiDocument;

/*
 * The API is snake_case and the code is camelCase. laravel-data converts what goes out
 * (config/data.php), and `resources/scripts/lib/wire.ts` what the panel's pages receive.
 * AnswerContract looks at the names in every answer of the whole suite.
 */

/** @return list<ReflectionProperty> the properties of every Data class */
function dataProperties(): array
{
    return collect(File::allFiles(app_path('Data')))
        ->map(fn (SplFileInfo $file) => 'App\\Data\\'.str_replace(['/', '.php'], ['\\', ''], Str::after($file->getPathname(), app_path('Data').'/')))
        ->filter(fn (string $class): bool => class_exists($class) && is_a($class, Data::class, true))
        ->flatMap(fn (string $class): array => (new ReflectionClass($class))->getConstructor()?->getParameters() ?? [])
        ->filter(fn (ReflectionParameter $parameter): bool => $parameter->isPromoted())
        ->map(fn (ReflectionParameter $parameter): ReflectionProperty => $parameter->getDeclaringClass()->getProperty($parameter->getName()))
        ->values()
        ->all();
}

/** Whether the docblock says that an array's keys are strings: they are data then, not names. */
function isKeyedByData(ReflectionProperty $property): bool
{
    $constructor = (string) $property->getDeclaringClass()->getConstructor()?->getDocComment();

    return preg_match('/@var\s+\??array<string,/', (string) $property->getDocComment()) === 1
        || preg_match('/@param\s+\??array<string,.*>(?:\|null)?\s+\$'.$property->getName().'\b/', $constructor) === 1;
}

it('has the same name for a property after both conversions', function () {
    $changed = collect(dataProperties())
        ->map(fn (ReflectionProperty $property): string => $property->getName())
        ->unique()
        // As `toCamelCase` in wire.ts does it.
        ->reject(fn (string $name): bool => preg_replace_callback('/_([a-z0-9])/', fn (array $match): string => strtoupper($match[1]), Str::snake($name)) === $name);

    expect($changed->all())->toBe([]);
});

it('converts every name except the ones that are data', function () {
    // Between the panel and Proxmox only, never in an answer.
    $internal = ['extra_properties', 'not_allowed_nodes'];

    $keyedByData = collect(dataProperties())
        ->filter(isKeyedByData(...))
        ->map(fn (ReflectionProperty $property) => Str::snake($property->getName()))
        ->unique()->diff($internal)->sort()->values();

    expect(collect(AnswerContract::keyedByData())->diff(['errors'])->sort()->values()->all())->toBe($keyedByData->all());

    // An object under one of those names isn't converted, so no other class may use it for its own.
    $taken = collect(dataProperties())
        ->filter(fn (ReflectionProperty $property): bool => in_array(Str::snake($property->getName()), AnswerContract::keyedByData(), true))
        ->filter(fn (ReflectionProperty $property): bool => is_a(ltrim((string) $property->getType(), '?'), Data::class, true))
        ->map(fn (ReflectionProperty $property): string => "{$property->class}::\${$property->getName()}");

    expect($taken->all())->toBe([]);
});

it('documents nothing in camelCase', function (string $api) {
    $spec = OpenApiDocument::for($api)->spec;
    $names = [];

    array_walk_recursive($spec, function (mixed $value, string|int $key) use (&$names) {
        if ($key === 'name') {
            $names[] = $value;
        }
    });

    foreach ($spec['components']['schemas'] as $schema) {
        $names = [...$names, ...array_keys($schema['properties'] ?? [])];
    }

    expect(array_values(array_filter(array_unique($names), fn (string $name): bool => preg_match('/[a-z][A-Z]/', $name) === 1)))->toBe([]);
})->with(['default', 'client']);

it('refuses the old name of a sort or a filter', function () {
    $token = app(CreateApplicationTokenService::class)->handle(User::factory()->create(['is_root_admin' => true]), 'test')->plainTextToken;

    $this->withToken($token)->getJson('/api/application/v1/users?sort=-created_at')->assertOk();
    $this->withToken($token)->getJson('/api/application/v1/users?sort=-createdAt')
        ->assertUnprocessable()->assertJsonPath('code', 'unknown_parameter');
    $this->withToken($token)->getJson('/api/application/v1/users?filter[externalId]=1')
        ->assertUnprocessable()->assertJsonPath('code', 'unknown_parameter');
});

it('stores what it keeps for itself with the names it has in PHP', function () {
    [$user, $node, $server] = createServerModel();

    // As every version so far wrote them.
    DB::table('servers')->where('id', $server->id)->update([
        'overage_penalty' => '{"action":"throttle","rate":2}',
        'address_change' => '{"changedAt":"2026-12-24T10:00:00+00:00","addresses":[],"ports":[{"protocol":"tcp","privatePort":22,"from":"203.0.113.9:20001","to":"203.0.113.9:20002"}]}',
    ]);
    $server->refresh();

    expect($server->overage_penalty)->toBeInstanceOf(OveragePenaltyData::class)
        ->and($server->address_change)->toBeInstanceOf(ServerAddressChangeData::class)
        ->and($server->address_change->ports[0]->privatePort)->toBe(22);

    // And so it stays, whatever the API calls them.
    $server->forceFill(['address_change' => $server->address_change])->save();
    $stored = json_decode((string) DB::table('servers')->where('id', $server->id)->value('address_change'), true);

    expect($stored)->toHaveKeys(['changedAt', 'addresses', 'ports'])
        ->and($stored['ports'][0])->toHaveKey('privatePort', 22);
});

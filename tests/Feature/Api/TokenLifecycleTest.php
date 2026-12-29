<?php

use App\Enums\Api\ApiKeyType;
use App\Enums\Audit\AuditEvent;
use App\Models\AuditLog;
use App\Models\PersonalAccessToken;
use App\Models\SystemActor;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;

describe('expiry', function (): void {
    it('mints an application token that expires', function (): void {
        $admin = User::factory()->create(['is_root_admin' => true]);
        $expires = now()->addDays(30)->startOfSecond();

        $response = $this->actingAs($admin)
            ->withSession(confirmedSession())
            ->postJson('/api/admin/tokens', ['name' => 'ci', 'expires_at' => $expires->toIso8601String()])
            ->assertSuccessful();

        expect(CarbonImmutable::parse($response->json('data.expires_at'))->equalTo($expires))->toBeTrue();

        expect(PersonalAccessToken::query()->latest('id')->first()->expires_at->equalTo($expires))->toBeTrue();
    });

    it('refuses an expiry in the past', function (): void {
        $user = User::factory()->create();

        $this->actingAs($user)->withSession(confirmedSession())
            ->postJson('/api/client/v1/account/api-keys', ['name' => 'cli', 'expires_at' => now()->subDay()->toIso8601String()])
            ->assertJsonValidationErrorFor('expires_at');
    });

    it('stops authenticating an expired token', function (): void {
        $user = User::factory()->create();
        $plain = $this->actingAs($user)->withSession(confirmedSession())
            ->postJson('/api/client/v1/account/api-keys', ['name' => 'cli', 'expires_at' => now()->addHour()->toIso8601String()])
            ->assertSuccessful()
            ->json('data.plain_text_token');

        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->travel(2)->hours();

        $this->withToken($plain)->getJson('/api/client/v1/servers')->assertUnauthorized();
    });
});

describe('the tokens:create command', function (): void {
    it('mints a scoped, restricted, expiring token and prints only the token', function (): void {
        $exit = Artisan::call('tokens:create', [
            '--name' => 'terraform',
            '--ability' => ['servers:write', 'nodes:read'],
            '--allow' => ['10.0.0.0/8'],
            '--expires' => '+90 days',
            '--plain' => true,
        ]);

        $plain = trim(Artisan::output());
        $token = PersonalAccessToken::findToken($plain);

        expect($exit)->toBe(0)
            ->and($token)->not->toBeNull()
            ->and($token->type)->toBe(ApiKeyType::APPLICATION)
            ->and($token->tokenable)->toBeInstanceOf(SystemActor::class)
            ->and($token->abilities)->toBe(['servers:write', 'nodes:read'])
            ->and($token->allowed_networks)->toBe(['10.0.0.0/8'])
            ->and($token->created_by)->toBeNull()
            ->and($token->expires_at->isFuture())->toBeTrue();

        $log = AuditLog::query()->where('event', AuditEvent::ADMIN_TOKEN_CREATED->value)->sole();
        expect($log->actor)->toBeInstanceOf(SystemActor::class)
            ->and($log->properties['via'])->toBe('cli');
    });

    it('mints a token that reaches the application api', function (): void {
        Artisan::call('tokens:create', ['--name' => 'bootstrap', '--plain' => true]);

        $this->withToken(trim(Artisan::output()))
            ->getJson('/api/application/v1/isos')
            ->assertOk();
    });

    it('refuses an unknown ability', function (): void {
        expect(Artisan::call('tokens:create', ['--name' => 'x', '--ability' => ['everything']]))->toBe(1)
            ->and(PersonalAccessToken::query()->count())->toBe(0);
    });

    it('needs a name', function (): void {
        expect(Artisan::call('tokens:create'))->toBe(1);
    });
});

describe('the tokens:revoke command', function (): void {
    beforeEach(function (): void {
        $this->mint = function (string $name) {
            Artisan::call('tokens:create', ['--name' => $name, '--plain' => true]);

            return trim(Artisan::output());
        };
    });

    it('revokes a token by its name', function (): void {
        $revoked = ($this->mint)('terraform');
        $kept = ($this->mint)('whmcs');

        expect(Artisan::call('tokens:revoke', ['name' => 'terraform']))->toBe(0);

        $this->withToken($revoked)->getJson('/api/application/v1/isos')->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->withToken($kept)->getJson('/api/application/v1/isos')->assertOk();

        $log = AuditLog::query()->where('event', AuditEvent::ADMIN_TOKEN_DELETED->value)->sole();
        expect($log->actor)->toBeInstanceOf(SystemActor::class)
            ->and($log->properties->toArray())->toBe(['name' => 'terraform', 'via' => 'cli']);
    });

    it('asks which one when several have the name', function (): void {
        [$old, $new] = [($this->mint)('ci'), ($this->mint)('ci')];
        $ids = PersonalAccessToken::query()->orderBy('id')->pluck('id');

        expect(Artisan::call('tokens:revoke', ['name' => 'ci']))->toBe(1)
            ->and(Artisan::output())->toContain('--id', (string) $ids[0], (string) $ids[1])
            ->and(PersonalAccessToken::query()->count())->toBe(2)
            ->and(Artisan::call('tokens:revoke', ['--id' => $ids[0]]))->toBe(0)
            ->and(PersonalAccessToken::findToken($old))->toBeNull()
            ->and(PersonalAccessToken::findToken($new))->not->toBeNull();
    });

    it('leaves the personal tokens of customers alone', function (): void {
        $token = User::factory()->create()->createToken('cli', ApiKeyType::ACCOUNT)->accessToken;

        expect(Artisan::call('tokens:revoke', ['name' => 'cli']))->toBe(1)
            ->and(Artisan::call('tokens:revoke', ['--id' => $token->id]))->toBe(1)
            ->and($token->fresh())->not->toBeNull();
    });

    it('needs a name or an ID', function (array $arguments): void {
        ($this->mint)('ci');

        expect(Artisan::call('tokens:revoke', $arguments))->toBe(1)
            ->and(PersonalAccessToken::query()->count())->toBe(1);
    })->with([
        'neither' => [[]],
        'both' => [['name' => 'ci', '--id' => 1]],
        'not an ID' => [['--id' => 'ci']],
    ]);
});

describe('personal tokens on the client api', function (): void {
    it('lets a token scoped to servers ask who it belongs to', function (): void {
        $user = User::factory()->create();
        $token = $user->createToken('cli', ApiKeyType::ACCOUNT, ['servers:read'])->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/client/v1/user')
            ->assertOk()
            ->assertJsonPath('data.id', $user->id);
    });

    it('does not set session cookies on a token request', function (): void {
        $user = User::factory()->create();
        $token = $user->createToken('cli', ApiKeyType::ACCOUNT, ['servers:read'])->plainTextToken;

        $response = $this->withToken($token)->getJson('/api/client/v1/servers')->assertOk();

        $names = collect($response->headers->getCookies())->map->getName()->all();
        expect($names)->not->toContain(config('session.cookie'))
            ->and($names)->not->toContain('XSRF-TOKEN');
    });

    it('still sets them for the panel session', function (): void {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->getJson('/api/client/v1/servers')->assertOk();

        expect(collect($response->headers->getCookies())->map->getName()->all())
            ->toContain(config('session.cookie'));
    });
});

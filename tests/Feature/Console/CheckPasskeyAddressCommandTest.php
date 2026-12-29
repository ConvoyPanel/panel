<?php

use App\Models\User;

use function Pest\Laravel\artisan;

beforeEach(function (): void {
    config(['passkeys.relying_party.id' => 'cloud.example.org']);
});

it('says who needs a recovery code at a new address', function (): void {
    User::factory()->create();
    $app = User::factory()->create(['two_factor_secret' => encrypt('secret'), 'two_factor_confirmed_at' => now()]);
    secondFactorPasskey($app);
    secondFactorPasskey(User::factory()->create(['suspended_at' => now()]));

    artisan('users:check-passkeys panel.example.com')->doesntExpectOutputToContain('passkey')->assertSuccessful();

    secondFactorPasskey(User::factory()->create(['email' => 'user@example.com']));

    artisan('users:check-passkeys panel.example.com')
        ->expectsOutput('user@example.com has a passkey as the only second step and will need a recovery code.');

    // Whoever has to let the others back in is named first.
    secondFactorPasskey(User::factory()->create(['email' => 'sam@example.com', 'is_root_admin' => true]));

    artisan('users:check-passkeys panel.example.com')
        ->expectsOutput('2 accounts have a passkey as their only second step and will need a recovery code, including sam@example.com.');
    artisan('users:check-passkeys Cloud.example.org')->doesntExpectOutputToContain('passkey');
});

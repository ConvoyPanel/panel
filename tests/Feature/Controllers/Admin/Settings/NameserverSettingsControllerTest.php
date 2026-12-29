<?php

use App\Enums\Audit\AuditEvent;
use App\Models\AuditLog;
use App\Models\User;
use App\Settings\NameserverSettings;

beforeEach(function (): void {
    $this->actingAs(User::factory()->create(['is_root_admin' => true]));
});

it('starts with public nameservers for both address families', function (): void {
    $this->getJson('/api/admin/settings/nameservers')
        ->assertOk()
        ->assertExactJson(['data' => [
            'ipv4' => ['1.1.1.1', '9.9.9.9'],
            'ipv6' => ['2606:4700:4700::1111', '2620:fe::fe'],
        ]]);
});

it('changes the default nameservers', function (): void {
    $this->putJson('/api/admin/settings/nameservers', ['ipv4' => ['8.8.8.8'], 'ipv6' => ['2001:4860:4860::8888']])
        ->assertOk()
        ->assertJsonPath('data.ipv4', ['8.8.8.8']);

    expect(app(NameserverSettings::class)->ipv6)->toBe(['2001:4860:4860::8888'])
        ->and(AuditLog::query()->forEvent(AuditEvent::ADMIN_SETTINGS_NAMESERVERS_UPDATED)->sole()->properties->get('nameservers'))
        ->toBe(['8.8.8.8', '2001:4860:4860::8888']);
});

it('refuses an address of the other family, and more than three', function (): void {
    $this->putJson('/api/admin/settings/nameservers', ['ipv4' => ['2620:fe::fe'], 'ipv6' => []])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['ipv4.0' => "2620:fe::fe isn't an IPv4 address.", 'ipv6']);

    $this->putJson('/api/admin/settings/nameservers', [
        'ipv4' => ['8.8.8.8', '8.8.4.4', '1.1.1.1', '1.0.0.1'],
        'ipv6' => ['2620:fe::fe'],
    ])->assertJsonValidationErrors('ipv4');
});

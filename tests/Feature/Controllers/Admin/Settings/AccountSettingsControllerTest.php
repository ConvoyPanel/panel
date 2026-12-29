<?php

use App\Enums\Audit\AuditEvent;
use App\Models\AuditLog;
use App\Models\User;
use App\Settings\AccountSettings;
use App\Settings\AuditSettings;

beforeEach(function (): void {
    $this->user = User::factory()->create(['is_root_admin' => true]);
});

it('starts permissive on every switch', function (): void {
    // The self-service screen shipped before this policy did, so an install that
    // upgrades into it must find nothing taken away.
    $this->actingAs($this->user)
        ->getJson('/api/admin/settings/account')
        ->assertOk()
        ->assertJsonPath('data.allow_name_change', true)
        ->assertJsonPath('data.allow_email_change', true)
        ->assertJsonPath('data.allow_password_change', true)
        ->assertJsonPath('data.allow_avatar_change', true)
        // Off until asked for: it makes the mailbox a way into the account.
        ->assertJsonPath('data.allow_password_reset', false)
        ->assertJsonPath('data.send_server_ready_email', true);
});

it('stores the policy it was given', function (): void {
    $this->actingAs($this->user)
        ->putJson('/api/admin/settings/account', [
            'allow_name_change' => false,
            'allow_email_change' => false,
            'allow_password_change' => true,
            'allow_avatar_change' => false,
            'allow_password_reset' => true,
            'send_server_ready_email' => false,
            'reveal_staff_identity' => true,
        ])
        ->assertOk()
        ->assertJsonPath('data.reveal_staff_identity', true)
        ->assertJsonPath('data.allow_name_change', false)
        ->assertJsonPath('data.allow_email_change', false)
        ->assertJsonPath('data.allow_password_change', true)
        ->assertJsonPath('data.allow_avatar_change', false)
        ->assertJsonPath('data.allow_password_reset', true)
        ->assertJsonPath('data.send_server_ready_email', false);

    $settings = app(AccountSettings::class)->refresh();

    expect($settings->allow_name_change)->toBeFalse()
        ->and($settings->allow_email_change)->toBeFalse()
        ->and($settings->allow_password_change)->toBeTrue()
        ->and($settings->allow_avatar_change)->toBeFalse()
        ->and($settings->allow_password_reset)->toBeTrue()
        ->and($settings->send_server_ready_email)->toBeFalse()
        ->and(app(AuditSettings::class)->refresh()->reveal_staff_identity)->toBeTrue();
});

it('records what the policy was changed to', function (): void {
    $this->actingAs($this->user)->putJson('/api/admin/settings/account', [
        'allow_name_change' => false,
        'allow_email_change' => true,
        'allow_password_change' => true,
        'allow_avatar_change' => true,
        'allow_password_reset' => false,
        'send_server_ready_email' => true,
        'reveal_staff_identity' => false,
    ]);

    $entry = AuditLog::query()
        ->where('event', '=', AuditEvent::ADMIN_SETTINGS_ACCOUNT_UPDATED)
        ->sole();

    expect($entry->properties['allow_name_change'])->toBeFalse()
        ->and($entry->subject_id)->toBeNull();
});

it('refuses a partial policy', function (): void {
    // One form over the whole policy: a body missing a switch is a broken
    // caller, not a request to leave that one alone.
    $this->actingAs($this->user)
        ->putJson('/api/admin/settings/account', ['allow_name_change' => false])
        ->assertStatus(422)
        ->assertJsonValidationErrors([
            'allow_email_change',
            'allow_password_change',
            'allow_avatar_change',
            'allow_password_reset',
            'send_server_ready_email',
            'reveal_staff_identity',
        ]);
});

it('is closed to a non-admin', function (): void {
    $this->actingAs(User::factory()->create(['is_root_admin' => false]))
        ->getJson('/api/admin/settings/account')
        ->assertForbidden();
});

<?php

use App\Http\Controllers\Client;
use App\Http\Middleware\Client\Server\AuthenticateServerAccess;
use App\Http\Middleware\DenyApiTokenAccess;
use App\Http\Middleware\RequireIdentityConfirmation;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Http\Controllers\ConfirmedTwoFactorAuthenticationController;
use Laravel\Fortify\Http\Controllers\TwoFactorAuthenticationController;

Route::get('/user', Client\SessionController::class);

// Page views for the telemetry report, batched by the browser. A token caller is not someone
// browsing the panel, so this is session-only. A tab sends every few minutes and when it is
// hidden, so ten a minute leaves room for someone switching tabs and little for a script.
Route::post('/telemetry/page-views', Client\PageViewController::class)
    ->middleware([DenyApiTokenAccess::class, 'throttle:10,1']);

// The whole account/security surface is session-only: an end-user API token must never be able to
// change the account it belongs to (password, 2FA, passkeys) or mint/revoke further tokens.
Route::prefix('/account')->middleware(DenyApiTokenAccess::class)->group(function (): void {
    Route::put('/password', [Client\PasswordController::class, 'update'])
        ->middleware('throttle:identity');

    // A display name and a picture are cosmetic and reversible, so they are not
    // gated. An email address is not: it is where a password reset lands, so
    // changing it needs the same confirmed identity as minting a credential.
    Route::patch('/profile', [Client\Account\ProfileController::class, 'update']);
    Route::post('/avatar', [Client\Account\AvatarController::class, 'store']);
    Route::delete('/avatar', [Client\Account\AvatarController::class, 'destroy']);
    Route::patch('/locale', [Client\Account\LocaleController::class, 'update']);

    Route::middleware(RequireIdentityConfirmation::class)->group(function (): void {
        Route::patch('/email', [Client\Account\ProfileController::class, 'updateEmail'])
            ->middleware('throttle:email-change');
    });

    // Reads stay ungated: both lists render straight onto the security page, so
    // requiring confirmation to *see* them would gate the page itself. Writes
    // mint credentials that outlive the session that created them — an API token
    // survives logout and a password change, an SSH key grants server access —
    // so they need the same identity confirmation as passkeys and 2FA. Without
    // it a live session alone (unattended browser, stolen cookie) could mint a
    // persistent credential while being unable to so much as view a 2FA QR code.
    Route::prefix('/api-keys')->group(function (): void {
        Route::get('/', [Client\Account\ApiKeyController::class, 'index']);

        Route::middleware(RequireIdentityConfirmation::class)->group(function (): void {
            Route::post('/', [Client\Account\ApiKeyController::class, 'store']);
            Route::delete('/{apiKey}', [Client\Account\ApiKeyController::class, 'destroy'])
                ->withoutScopedBindings();
        });
    });

    Route::prefix('/ssh-keys')->group(function (): void {
        Route::get('/', [Client\Account\SSHKeyController::class, 'index']);

        Route::middleware(RequireIdentityConfirmation::class)->group(function (): void {
            Route::post('/', [Client\Account\SSHKeyController::class, 'store']);
            Route::delete('/{sshKey}', [Client\Account\SSHKeyController::class, 'destroy'])
                ->withoutScopedBindings();
        });
    });

    // Revoking signs a device out, the owner's own included if this cookie is the stolen one, so
    // it needs a confirmed identity. The list stays ungated: it renders onto the security page.
    Route::prefix('/sessions')->group(function (): void {
        Route::get('/', [Client\Account\SessionRecordController::class, 'index']);

        Route::middleware(RequireIdentityConfirmation::class)->group(function (): void {
            Route::delete('/', [Client\Account\SessionRecordController::class, 'destroyOthers']);
            Route::delete('/{sessionRecord}', [Client\Account\SessionRecordController::class, 'destroy'])
                ->withoutScopedBindings();
        });
    });

    // Federated (OAuth/OIDC) identities linked to the account. Linking itself is a browser redirect
    // flow (Auth\OAuthController), which checks the same confirmation before it starts — only
    // listing/unlinking are JSON here. Unlinking is gated like removing any other credential.
    Route::prefix('/oauth-connections')->group(function (): void {
        Route::get('/', [Client\Account\OAuthConnectionController::class, 'index']);

        Route::middleware(RequireIdentityConfirmation::class)->group(function (): void {
            Route::delete('/{oauthConnection}', [Client\Account\OAuthConnectionController::class, 'destroy'])
                ->withoutScopedBindings();
        });
    });

    Route::prefix('/passkeys')
        ->middleware(RequireIdentityConfirmation::class)
        ->group(function (): void {
            Route::get('/', [Client\PasskeyController::class, 'index']);
            Route::get('/registration-options', [Client\PasskeyController::class, 'create']);
            Route::post('/verify-registration', [Client\PasskeyController::class, 'store']);

            Route::middleware('can:update,passkey')->group(function (): void {
                Route::post('/{passkey}/rename', [Client\PasskeyController::class, 'rename']);
                Route::delete('/{passkey}', [Client\PasskeyController::class, 'destroy']);
            });
        });

    Route::get('/authenticator/status', [Client\AuthenticatorController::class, 'status']);
    Route::prefix('/authenticator')
        ->middleware(RequireIdentityConfirmation::class)
        ->group(function (): void {
            Route::post('/enable', [TwoFactorAuthenticationController::class, 'store']);
            Route::post('/disable', [TwoFactorAuthenticationController::class, 'destroy']);
            // Proves the user actually scanned the secret. `enable` only mints
            // it; nothing is enabled until a generated code lands here.
            Route::post('/confirm', [ConfirmedTwoFactorAuthenticationController::class, 'store']);
            Route::get('/qr-code', [Client\AuthenticatorController::class, 'qrCode']);
            Route::get('/secret-key', [Client\AuthenticatorController::class, 'secretKey']);
        });

    // Not nested under /authenticator: one set of codes backs every second
    // factor, so a TOTP-shaped URL misdescribes them. See RecoveryCodeController.
    Route::get('/recovery-codes/status', [Client\RecoveryCodeController::class, 'status']);
    Route::prefix('/recovery-codes')
        ->middleware(RequireIdentityConfirmation::class)
        ->group(function (): void {
            Route::get('/', [Client\RecoveryCodeController::class, 'index']);
            Route::post('/regenerate', [Client\RecoveryCodeController::class, 'store']);
        });
});

Route::get('/servers', [Client\Servers\ServerController::class, 'index']);

Route::prefix('/servers/{server}')->middleware(
    [AuthenticateServerAccess::class],
)->group(function (): void {
    Route::get('/', [Client\Servers\ServerController::class, 'show'])
        ->name('servers.show');

    // The server's activity feed (GitHub #53). Read-only; the visibility filtering that keeps
    // admin-only events out of a customer's view lives in the controller.
    Route::get(
        '/audit-logs',
        Client\Servers\AuditLogController::class,
    )->name('servers.show.audit-logs')->middleware('can:viewActivity,server');

    Route::get(
        '/deployment',
        [Client\Servers\ServerController::class, 'getDeployment'],
    )->name('servers.show.deployment');

    Route::post(
        '/retry-installation',
        [Client\Servers\ServerController::class, 'retryInstallation'],
    )->name('servers.show.retry-installation');

    // GET /state reads the guest's live condition; POST /power sends a command. They were the
    // same path with opposite meanings, which is what made `{state: 'start'}` look reasonable.
    Route::get(
        '/state',
        [Client\Servers\ServerController::class, 'getState'],
    )->name('servers.show.state');
    Route::post(
        '/power',
        [Client\Servers\ServerController::class, 'sendPowerCommand'],
    )->name('servers.show.power');

    Route::post(
        '/create-console-session',
        [Client\Servers\ServerController::class, 'createConsoleSession'],
    );

    Route::get('/addresses', Client\Servers\AddressController::class);
    Route::delete('/address-change', [Client\Servers\AddressChangeController::class, 'destroy'])
        ->middleware('can:dismissAddressChange,server');

    Route::get('/statistics', Client\Servers\StatisticController::class);
    Route::get('/bandwidth', Client\Servers\BandwidthController::class);
    Route::get('/resources', Client\Servers\ResourceController::class);
    Route::get('/host-keys', Client\Servers\HostKeyController::class)
        ->name('servers.show.host-keys');

    Route::prefix('/backups')->group(function (): void {
        Route::get('/', [Client\Servers\BackupController::class, 'index'])
            ->name('servers.show.backups')
            ->middleware('can:viewBackups,server');
        Route::post(
            '/',
            [Client\Servers\BackupController::class, 'store'],
        );
        Route::post(
            '/{backup}/restore',
            [Client\Servers\BackupController::class, 'restore'],
        )->name('servers.show.backups.restore');
        Route::patch(
            '/{backup}',
            [Client\Servers\BackupController::class, 'update'],
        );
        Route::delete(
            '/{backup}',
            [Client\Servers\BackupController::class, 'destroy'],
        );
    });

    // Reading them rides with listing backups; anything that changes one needs
    // backup.schedule. A policy is the admin's, so it is reached by uuid rather
    // than through the server, and the controller checks it covers this one.
    Route::prefix('/backup-schedules')->group(function (): void {
        Route::get('/', [Client\Servers\BackupScheduleController::class, 'index'])
            ->middleware('can:viewBackups,server');
        Route::post('/', [Client\Servers\BackupScheduleController::class, 'store']);
        Route::put('/{backupSchedule}', [Client\Servers\BackupScheduleController::class, 'update']);
        Route::delete('/{backupSchedule}', [Client\Servers\BackupScheduleController::class, 'destroy'])
            ->middleware('can:manageBackupSchedules,server');
    });

    // Opted out route by route: on the group, the file-wide scopeBindings() wins.
    Route::prefix('/backup-policies/{backupPolicy}')->group(function (): void {
        Route::put('/', [Client\Servers\BackupPolicyOverrideController::class, 'update'])
            ->withoutScopedBindings();
        Route::post('/reset', [Client\Servers\BackupPolicyOverrideController::class, 'reset'])
            ->middleware('can:manageBackupSchedules,server')
            ->withoutScopedBindings();
    });

    // Read and written straight through to Proxmox -- a rule's position is an
    // index into the remote ruleset, not a Convoy model, so nothing here can
    // be scope-bound to the server.
    Route::prefix('/firewall')->withoutScopedBindings()->group(function (): void {
        Route::get('/options', [Client\Servers\FirewallController::class, 'options'])
            ->middleware('can:viewFirewall,server');
        Route::put('/options', [Client\Servers\FirewallController::class, 'updateOptions']);

        Route::get('/rules', [Client\Servers\FirewallController::class, 'index'])
            ->middleware('can:viewFirewall,server');
        Route::post('/rules', [Client\Servers\FirewallController::class, 'store']);
        Route::put(
            '/rules/{position}',
            [Client\Servers\FirewallController::class, 'update'],
        )->whereNumber('position');
        Route::put(
            '/rules/{position}/move',
            [Client\Servers\FirewallController::class, 'move'],
        )->whereNumber('position');
        Route::delete(
            '/rules/{position}',
            [Client\Servers\FirewallController::class, 'destroy'],
        )->whereNumber('position');

        // The admin's policies: read with the rules, turned off where the admin
        // allowed it. A policy belongs to no server, so the controller checks
        // it covers this one.
        Route::get('/policies', [Client\Servers\FirewallPolicyController::class, 'index'])
            ->middleware('can:viewFirewall,server');
        Route::put('/policies/{firewallPolicy}', [Client\Servers\FirewallPolicyController::class, 'update'])
            ->withoutScopedBindings();

        Route::middleware('can:viewFirewall,server')->group(function (): void {
            Route::get('/refs', [Client\Servers\FirewallController::class, 'refs']);
            Route::get('/macros', [Client\Servers\FirewallController::class, 'macros']);
            Route::get('/log', [Client\Servers\FirewallController::class, 'log']);
        });
    });

    /*
     * Public ports on the node forwarded to this server. They let traffic in,
     * so they sit under the firewall permissions. `{port_forward}` is scope-
     * bound through `{server}`.
     */
    Route::prefix('/port-forwards')->group(function (): void {
        Route::get('/', [Client\Servers\PortForwardController::class, 'index'])
            ->middleware('can:viewFirewall,server');
        Route::post('/', [Client\Servers\PortForwardController::class, 'store']);
        Route::put('/{port_forward}', [Client\Servers\PortForwardController::class, 'update']);
        Route::delete('/{port_forward}', [Client\Servers\PortForwardController::class, 'destroy']);
    });

    /*
     * Who else may reach this server. Owner-only: `manageSubusers` is a policy ability nothing
     * but ownership (or `servers.manage`) satisfies, so there is no sub-user grant that reaches
     * this group. `{subuser}` scopes through `{server}`, so a grant on another server 404s.
     */
    Route::prefix('/subusers')->middleware('can:manageSubusers,server')->group(function (): void {
        Route::get('/', [Client\Servers\SubuserController::class, 'index']);
        Route::post('/', [Client\Servers\SubuserController::class, 'store'])->middleware('throttle:sharing');
        Route::patch('/{subuser}', [Client\Servers\SubuserController::class, 'update']);
        Route::delete('/{subuser}', [Client\Servers\SubuserController::class, 'destroy']);
    });

    Route::prefix('/settings')->group(function (): void {
        Route::post(
            '/rename',
            [Client\Servers\SettingsController::class, 'rename'],
        );
        Route::get(
            '/image-groups',
            [Client\Servers\SettingsController::class, 'getImageGroups'],
        )->name('servers.image-groups.index')->middleware('can:reinstall,server');
        Route::get(
            '/reinstall',
            [Client\Servers\SettingsController::class, 'previewReinstall'],
        )->name('servers.show.reinstall-preview')->middleware('can:reinstall,server');
        Route::post(
            '/reinstall',
            [Client\Servers\SettingsController::class, 'reinstall'],
        )->name('servers.show.reinstall');
        Route::delete(
            '/reinstall',
            [Client\Servers\SettingsController::class, 'cancelReinstall'],
        )->name('servers.show.reinstall-cancel')->middleware('can:reinstall,server');

        // Devices plus the boot ordering over them, from one config read.
        // Either permission opens it: the boot-order editor and the rebuild picker both start
        // from the same device read.
        Route::get(
            '/hardware/storage',
            [Client\Servers\SettingsController::class, 'getStorage'],
        )->middleware('can:viewStorage,server');
        Route::put(
            '/hardware/boot-order',
            [Client\Servers\SettingsController::class, 'updateBootOrder'],
        );

        // The serial device the terminal console attaches to. Read before
        // offering that console, written when the user opts to add one.
        Route::get(
            '/hardware/serial-console',
            [Client\Servers\SettingsController::class, 'getSerialConsole'],
        )->name('servers.show.serial-console')->middleware('can:configureConsole,server');
        Route::post(
            '/hardware/serial-console',
            [Client\Servers\SettingsController::class, 'enableSerialConsole'],
        )->name('servers.show.serial-console.enable')->middleware('can:configureConsole,server');

        // The same for the display console: a VM whose display is a serial
        // terminal has no VNC server for it to attach to.
        Route::get(
            '/hardware/display-console',
            [Client\Servers\SettingsController::class, 'getDisplayConsole'],
        )->name('servers.show.display-console')->middleware('can:configureConsole,server');
        Route::post(
            '/hardware/display-console',
            [Client\Servers\SettingsController::class, 'enableDisplayConsole'],
        )->name('servers.show.display-console.enable')->middleware('can:configureConsole,server');

        Route::get(
            '/hardware/isos',
            [Client\Servers\SettingsController::class, 'getMedia'],
        )->middleware('can:manageMedia,server');

        // What is in the drives, by drive: it can have left the library since.
        Route::get(
            '/hardware/media',
            [Client\Servers\SettingsController::class, 'getMountedMedia'],
        )->middleware('can:manageMedia,server');
        Route::delete(
            '/hardware/media/{drive}',
            [Client\Servers\SettingsController::class, 'ejectMedia'],
        )->middleware('can:manageMedia,server');

        // {iso} cannot be scoped through {server}: the library is panel-wide,
        // so an ISO has no node_id or server_id to resolve against and no
        // Server::isos() for scoped binding to call. MediaRequest carries the
        // gate that does apply here, and RouteScopingTest records the opt-out.
        Route::post(
            '/hardware/isos/{iso}/mount',
            [Client\Servers\SettingsController::class, 'mountMedia'],
        )->withoutScopedBindings();
        Route::post(
            '/hardware/isos/{iso}/unmount',
            [Client\Servers\SettingsController::class, 'unmountMedia'],
        )->withoutScopedBindings();

        Route::get(
            '/network',
            [Client\Servers\SettingsController::class, 'getNetworkSettings'],
        )->middleware('can:updateNetworkSettings,server');
        Route::put(
            '/network',
            [Client\Servers\SettingsController::class, 'updateNetworkSettings'],
        );

        Route::get(
            '/auth',
            [Client\Servers\SettingsController::class, 'getAuthSettings'],
        )->middleware('can:updateAuthSettings,server');
        Route::put(
            '/auth',
            [Client\Servers\SettingsController::class, 'updateAuthSettings'],
        );
    });
});

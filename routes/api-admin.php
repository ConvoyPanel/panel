<?php

use App\Http\Controllers\Admin;
use App\Http\Middleware\Admin\Server\RequireReadyServer;
use App\Http\Middleware\Admin\Server\ValidateServerLifecycleMiddleware;
use App\Http\Middleware\DenyApiTokenAccess;
use App\Http\Middleware\RequireIdentityConfirmation;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Overview Controller Route
|--------------------------------------------------------------------------
|
| Endpoint: /api/admin/overview
|
*/
Route::get('/overview', Admin\OverviewController::class);
// Session-only: a notice is dismissed for the admin reading it, and a token is nobody's dashboard.
Route::middleware(DenyApiTokenAccess::class)->group(function (): void {
    Route::get('/overview/update-notices', [Admin\UpdateNoticeController::class, 'index']);
    Route::post('/overview/update-notices/dismiss', [Admin\UpdateNoticeController::class, 'dismiss']);
});

/*
|--------------------------------------------------------------------------
| Audit Log Route
|--------------------------------------------------------------------------
|
| Endpoint: /api/admin/audit-logs
|
| The panel-wide audit feed. Filterable by event, area prefix, actor, subject
| and date range; see App\Http\Controllers\Admin\AuditLogController.
|
*/
Route::get('/audit-logs', Admin\AuditLogController::class);

/*
|--------------------------------------------------------------------------
| Version Controller Routes
|--------------------------------------------------------------------------
|
| Endpoint: /api/admin/version
|
| What this panel is running and whether a newer release exists. The read is
| served from the last scheduled check; `check` is the manual refresh, and is
| throttled because the limit that matters is GitHub's.
|
*/
Route::get('/version', [Admin\VersionController::class, 'show']);
Route::post('/version/check', [Admin\VersionController::class, 'check'])
    ->middleware('throttle:10,1');

/*
|--------------------------------------------------------------------------
| Node Change Routes
|--------------------------------------------------------------------------
|
| Endpoint: /api/admin/node-changes
|
| After a backup of the panel is restored, changes to nodes are paused until
| an admin has compared its servers with the VMs on the nodes. That takes a
| person, so no token gets here.
|
*/
Route::prefix('/node-changes')->middleware(DenyApiTokenAccess::class)->group(function (): void {
    Route::get('/', [Admin\NodeChangeController::class, 'show']);
    Route::get('/comparison', [Admin\NodeChangeController::class, 'comparison']);
    Route::post('/resume', [Admin\NodeChangeController::class, 'resume']);
});

/*
|--------------------------------------------------------------------------
| Node Controller Routes
|--------------------------------------------------------------------------
|
| Endpoint: /api/admin/nodes
|
*/
// Storage across every node. Node-scoped storage lives under /nodes/{node}/storages;
// this is the inventory, for the questions that are not about one host.
Route::get('/storages', Admin\StorageInventoryController::class);
Route::get('/storages/{storage}/consumers', Admin\StorageConsumerController::class);
// The only backup delete was the client's, scoped to a server. An operator
// clearing a full disk should not have to find the owning server first.
Route::delete('/backups/{backup}', [Admin\StorageBackupController::class, 'destroy']);

Route::post('/clusters/{cluster}/unflag', [Admin\ClusterController::class, 'unflag']);
Route::post('/clusters/{cluster}/firewall/enable', [Admin\ClusterController::class, 'enableFirewall']);

Route::prefix('/nodes')->group(function (): void {
    Route::get('/', [Admin\Nodes\NodeController::class, 'index']);
    Route::get('/tags', [Admin\Nodes\NodeController::class, 'tags']);
    Route::get('/updates', [Admin\Nodes\NodeController::class, 'updates']);

    Route::prefix('/{node}')->group(function (): void {
        Route::get('/', [Admin\Nodes\NodeController::class, 'show']);
        Route::get('/status', Admin\Nodes\NodeStatusController::class);
        Route::get('/guests', Admin\Nodes\NodeGuestController::class);
        Route::get('/connectivity', [Admin\Nodes\NodeConnectivityController::class, 'show']);
        Route::patch('/connectivity', [Admin\Nodes\NodeConnectivityController::class, 'update']);
        Route::post('/connectivity/retry', [Admin\Nodes\NodeConnectivityController::class, 'retry']);
        // The VMID range is the node's scope's: on a clustered node, the whole cluster's.
        Route::get('/vmids', [Admin\Nodes\NodeVmidController::class, 'show']);
        Route::put('/vmids', [Admin\Nodes\NodeVmidController::class, 'update']);
        Route::post('/test-connection', Admin\Nodes\NodeConnectionTestController::class);
        Route::put('/', [Admin\Nodes\NodeController::class, 'update']);
        Route::patch('/', [Admin\Nodes\NodeController::class, 'patch']);
        Route::delete('/', [Admin\Nodes\NodeController::class, 'destroy']);
        // Re-keys the agent on this host. The node is the installation, so this
        // hangs off the node rather than off a record of its own.
        Route::post('/agent/enrollment', [Admin\Nodes\NodeController::class, 'agentEnrollment']);
        Route::post('/cluster-ca/approve', [Admin\Nodes\NodeController::class, 'approveClusterCa']);

        Route::prefix('/storages')->group(function (): void {
            Route::get('/', [Admin\Nodes\StorageController::class, 'index']);
            Route::get('/proxmox', [Admin\Nodes\StorageController::class, 'fetchFromProxmox']);
            Route::post('/', [Admin\Nodes\StorageController::class, 'store']);
            Route::put('/backup-order', [Admin\Nodes\StorageController::class, 'updateBackupOrder']);

            Route::put('/{storage}', [Admin\Nodes\StorageController::class, 'update']);
            Route::delete('/{storage}', [Admin\Nodes\StorageController::class, 'destroy']);
        });

        Route::prefix('/network-interfaces')->group(function (): void {
            Route::get('/', [Admin\Nodes\NetworkInterfaceController::class, 'index']);
            Route::get('/proxmox', [Admin\Nodes\NetworkInterfaceController::class, 'fetchFromProxmox']);
            Route::post('/', [Admin\Nodes\NetworkInterfaceController::class, 'store']);
            Route::get('/nat', [Admin\Nodes\NetworkInterfaceController::class, 'natWarnings']);
            Route::post('/nat', [Admin\Nodes\NetworkInterfaceController::class, 'storeNat']);
            Route::put('/{network_interface}', [Admin\Nodes\NetworkInterfaceController::class, 'update']);
            Route::delete('/{network_interface}', [Admin\Nodes\NetworkInterfaceController::class, 'destroy']);
            Route::put('/{network_interface}/node-access', [Admin\Nodes\NetworkInterfaceController::class, 'updateAccess']);
            Route::get('/{network_interface}/node-access/dns-clients', [Admin\Nodes\NetworkInterfaceController::class, 'dnsClients']);

            /*
             * Endpoint: /api/admin/nodes/{node}/network-interfaces/{network_interface}/vlans
             *
             * A VLAN is only meaningful within its bridge, so it is nested
             * rather than addressed globally — `scopeBindings()` on the group
             * then keeps a VLAN from being reached through another interface.
             */
            Route::prefix('/{network_interface}/vlans')->group(function (): void {
                Route::get('/', [Admin\Nodes\VlanController::class, 'index']);
                Route::post('/', [Admin\Nodes\VlanController::class, 'store']);
                Route::put('/{vlan}', [Admin\Nodes\VlanController::class, 'update']);
                Route::delete('/{vlan}', [Admin\Nodes\VlanController::class, 'destroy']);
            });
        });

        /*
        |--------------------------------------------------------------------------
        | Node Addresses Controller Routes
        |--------------------------------------------------------------------------
        |
        | Endpoint: /api/admin/nodes/{node}/addresses
        |
        */
        Route::get(
            '/addresses',
            [Admin\Nodes\AddressController::class, 'index'],
        );
        Route::post(
            '/addresses/resolve',
            [Admin\Nodes\AddressController::class, 'resolve'],
        );

        /*
         |--------------------------------------------------------------------------
         | Node Helpers Routes
         |--------------------------------------------------------------------------
         */
    });
});

/*
|--------------------------------------------------------------------------
| Server Preset Controller Routes
|--------------------------------------------------------------------------
|
| Endpoint: /api/admin/server-presets
|
| Sits beside /servers rather than under it: a preset is not a server, and
| nesting it would have to share the `{server}` binding it has nothing to do
| with.
|
*/
Route::prefix('/server-presets')->group(function (): void {
    Route::get('/', [Admin\ServerPresetController::class, 'index']);
    Route::post('/', [Admin\ServerPresetController::class, 'store']);

    Route::prefix('/{server_preset}')->group(function (): void {
        Route::get('/', [Admin\ServerPresetController::class, 'show']);
        Route::put('/', [Admin\ServerPresetController::class, 'update']);
        Route::delete('/', [Admin\ServerPresetController::class, 'destroy']);
    });
});

/*
|--------------------------------------------------------------------------
| Backup Policy Routes
|--------------------------------------------------------------------------
|
| Endpoint: /api/admin/backup-policies
|
| Recurring backups for every server, or for some by tag. A node's
| page lists the ones covering it with `filter[node]`, rather than through a
| nested route, because a policy may cover many nodes and belongs to none.
|
*/
Route::prefix('/backup-policies')->group(function (): void {
    Route::get('/', [Admin\BackupPolicyController::class, 'index']);
    Route::post('/', [Admin\BackupPolicyController::class, 'store']);

    Route::prefix('/{backup_policy}')->group(function (): void {
        Route::get('/', [Admin\BackupPolicyController::class, 'show']);
        Route::put('/', [Admin\BackupPolicyController::class, 'update']);
        Route::delete('/', [Admin\BackupPolicyController::class, 'destroy']);
    });
});

/*
|--------------------------------------------------------------------------
| Firewall Policy Routes
|--------------------------------------------------------------------------
|
| Endpoint: /api/admin/firewall-policies
|
| Firewall rules above the client's own on every server, or on some by tag. A
| node's page lists the ones covering it with `filter[node]`.
|
*/
Route::prefix('/firewall-policies')->group(function (): void {
    Route::get('/', [Admin\FirewallPolicyController::class, 'index']);
    Route::post('/', [Admin\FirewallPolicyController::class, 'store']);

    Route::prefix('/{firewall_policy}')->group(function (): void {
        Route::get('/', [Admin\FirewallPolicyController::class, 'show']);
        Route::put('/', [Admin\FirewallPolicyController::class, 'update']);
        Route::delete('/', [Admin\FirewallPolicyController::class, 'destroy']);
    });
});

/*
|--------------------------------------------------------------------------
| Server Controller Routes
|--------------------------------------------------------------------------
|
| Endpoint: /api/admin/servers
|
*/
Route::prefix('/servers')->group(function (): void {
    Route::get('/', [Admin\ServerController::class, 'index']);
    Route::post('/', [Admin\ServerController::class, 'store']);
    // Before /{server}, like the import wizard below.
    Route::get('/placement', [Admin\ServerPlacementController::class, 'show']);
    Route::get('/tags', [Admin\ServerTagController::class, 'index']);
    Route::patch('/tags', [Admin\ServerTagController::class, 'update']);
    Route::get('/bandwidth', [Admin\ServerBandwidthController::class, 'index']);

    // Several servers to one node, one after another. Before /{server}, like
    // the import below.
    Route::post('/migrations', [Admin\ServerMigrationQueueController::class, 'store']);
    Route::delete('/migrations', [Admin\ServerMigrationQueueController::class, 'destroy']);

    // The import wizard. Guests on registered nodes that Convoy doesn't own,
    // read from the /cluster/resources the poll already uses and never stored.
    // Registered before /{server} so "import" is never read as a server.
    Route::prefix('/import/guests')->group(function (): void {
        Route::get('/', [Admin\GuestImportController::class, 'index']);

        Route::prefix('/{node}/{vmid}')
            ->whereNumber('vmid')
            ->group(function (): void {
                Route::get('/', [Admin\GuestImportController::class, 'show']);
                Route::post('/', [Admin\GuestImportController::class, 'store']);
            });
    });

    Route::prefix('/{server}')
        ->middleware(ValidateServerLifecycleMiddleware::class)
        ->group(function (): void {
            Route::get('/', [Admin\ServerController::class, 'show'])
                ->withoutMiddleware(
                    ValidateServerLifecycleMiddleware::class,
                );
            Route::patch('/', [Admin\ServerController::class, 'update'])
                ->withoutMiddleware(
                    ValidateServerLifecycleMiddleware::class,
                );
            // A deletion that failed can be retried, so the controller makes its own check.
            Route::delete('/', [Admin\ServerController::class, 'destroy'])
                ->withoutMiddleware(
                    ValidateServerLifecycleMiddleware::class,
                );

            // For a server flagged because Convoy doesn't recognize the VM at its VMID. Also one
            // whose deletion failed for that reason.
            Route::post('/confirm-guest', [Admin\ServerController::class, 'confirmGuest'])
                ->withoutMiddleware(ValidateServerLifecycleMiddleware::class);

            Route::get('/bandwidth', [Admin\ServerBandwidthController::class, 'show'])
                ->withoutMiddleware(ValidateServerLifecycleMiddleware::class);

            // GET /state reads the guest's live condition; POST /power sends a command. They
            // were the same path with opposite meanings, which is what made `{state: 'start'}`
            // look reasonable.
            Route::get('/state', [Admin\ServerController::class, 'getState']);
            Route::post('/power', [Admin\ServerController::class, 'sendPowerCommand']);

            Route::prefix('/disks')->scopeBindings()->group(function (): void {
                Route::get('/', [Admin\ServerDiskController::class, 'index']);
                Route::post('/', [Admin\ServerDiskController::class, 'store']);
                Route::patch('/{disk}', [Admin\ServerDiskController::class, 'update']);
                Route::post('/{disk}/move', [Admin\ServerDiskController::class, 'move']);
                Route::delete('/{disk}', [Admin\ServerDiskController::class, 'destroy']);
            });

            Route::prefix('/addresses')->scopeBindings()->group(function (): void {
                Route::get('/', [Admin\ServerAddressController::class, 'index']);
                Route::post('/', [Admin\ServerAddressController::class, 'store']);
                Route::post('/{address}/primary', [Admin\ServerAddressController::class, 'primary']);
                Route::delete('/{address}', [Admin\ServerAddressController::class, 'destroy']);
            });

            /*
             * Moving a server to another node. The two reads
             * draw and resolve the choice; the POST commits it. See
             * App\Http\Controllers\Admin\ServerMigrationController.
             */
            Route::prefix('/migration')->group(function (): void {
                Route::get('/', [Admin\ServerMigrationController::class, 'index']);
                // `{destination}` is an id rather than a bound Node on purpose.
                // The whole admin API is registered with scopeBindings(), and a
                // bound model nested under {server} would be resolved through
                // Server::nodes(), a relation that does not and should not
                // exist -- the destination is not a child of the server.
                Route::get('/{destination}', [Admin\ServerMigrationController::class, 'show'])
                    ->whereNumber('destination');
                Route::post('/', [Admin\ServerMigrationController::class, 'store']);
                Route::delete('/', [Admin\ServerMigrationController::class, 'cancel']);
                Route::post('/resume', [Admin\ServerMigrationController::class, 'resume']);
                Route::delete('/failure', [Admin\ServerMigrationController::class, 'dismissFailure']);
            });

            Route::prefix('/settings')->group(function (): void {
                Route::patch(
                    '/build',
                    [Admin\ServerController::class, 'updateBuild'],
                );

                Route::post(
                    '/suspend',
                    [Admin\ServerController::class, 'suspend'],
                );
                Route::post(
                    '/unsuspend',
                    [Admin\ServerController::class, 'unsuspend'],
                );
            });

            /*
             * The client area's per-server operations, on the same paths as under
             * /api/client/v1/servers/{server}, so an integration holding an application token
             * can rebuild a server, reset its credentials or take a backup without a
             * customer's account. The controllers are the client ones (see
             * Admin\Servers\BackupController for why they are subclasses).
             */
            // Readable whatever the lifecycle: a deletion that failed is when its reason is wanted.
            Route::get('/deployment', [Admin\Servers\DeploymentController::class, 'getDeployment'])
                ->withoutMiddleware(ValidateServerLifecycleMiddleware::class);
            Route::post('/retry-installation', [Admin\Servers\DeploymentController::class, 'retryInstallation']);
            Route::get('/settings/reinstall', [Admin\Servers\SettingsController::class, 'previewReinstall']);
            Route::post('/settings/reinstall', [Admin\Servers\SettingsController::class, 'reinstall']);
            Route::delete('/settings/reinstall', [Admin\Servers\SettingsController::class, 'cancelReinstall']);

            Route::middleware(RequireReadyServer::class)->group(function (): void {
                Route::post('/create-console-session', [Admin\Servers\ConsoleController::class, 'createConsoleSession']);

                Route::get('/statistics', Admin\Servers\StatisticController::class);
                Route::get('/resources', Admin\Servers\ResourceController::class);

                Route::prefix('/backups')->group(function (): void {
                    Route::get('/', [Admin\Servers\BackupController::class, 'index']);
                    Route::post('/', [Admin\Servers\BackupController::class, 'store']);
                    Route::post('/{backup}/restore', [Admin\Servers\BackupController::class, 'restore']);
                    Route::post('/apply-settings', [Admin\Servers\BackupController::class, 'applySettings']);
                    Route::patch('/{backup}', [Admin\Servers\BackupController::class, 'update']);
                    Route::delete('/{backup}', [Admin\Servers\BackupController::class, 'destroy']);
                });

                // A rule's position is an index into the remote ruleset, not a model, so
                // there is nothing to scope through the server.
                Route::prefix('/firewall')->withoutScopedBindings()->group(function (): void {
                    Route::get('/options', [Admin\Servers\FirewallController::class, 'options']);
                    Route::put('/options', [Admin\Servers\FirewallController::class, 'updateOptions']);
                    Route::get('/rules', [Admin\Servers\FirewallController::class, 'index']);
                    Route::post('/rules', [Admin\Servers\FirewallController::class, 'store']);
                    Route::put('/rules/{position}', [Admin\Servers\FirewallController::class, 'update'])
                        ->whereNumber('position');
                    Route::put('/rules/{position}/move', [Admin\Servers\FirewallController::class, 'move'])
                        ->whereNumber('position');
                    Route::delete('/rules/{position}', [Admin\Servers\FirewallController::class, 'destroy'])
                        ->whereNumber('position');
                    Route::get('/refs', [Admin\Servers\FirewallController::class, 'refs']);
                    Route::get('/macros', [Admin\Servers\FirewallController::class, 'macros']);
                    Route::get('/log', [Admin\Servers\FirewallController::class, 'log']);
                });

                // `{port_forward}` is scope-bound through `{server}`.
                Route::prefix('/port-forwards')->group(function (): void {
                    Route::get('/', [Admin\Servers\PortForwardController::class, 'index']);
                    Route::post('/', [Admin\Servers\PortForwardController::class, 'store']);
                    Route::put('/{port_forward}', [Admin\Servers\PortForwardController::class, 'update']);
                    Route::delete('/{port_forward}', [Admin\Servers\PortForwardController::class, 'destroy']);
                });

                Route::prefix('/subusers')->group(function (): void {
                    Route::get('/', [Admin\Servers\SubuserController::class, 'index']);
                    Route::post('/', [Admin\Servers\SubuserController::class, 'store']);
                    Route::patch('/{subuser}', [Admin\Servers\SubuserController::class, 'update']);
                    Route::delete('/{subuser}', [Admin\Servers\SubuserController::class, 'destroy']);
                });

                Route::prefix('/settings')->group(function (): void {
                    // Admin only, unlike the client-area routes around it.
                    Route::get('/hardware', [Admin\Servers\HardwareController::class, 'show']);
                    Route::patch('/hardware', [Admin\Servers\HardwareController::class, 'update']);
                    Route::get('/hardware/storage', [Admin\Servers\SettingsController::class, 'getStorage']);
                    Route::put('/hardware/boot-order', [Admin\Servers\SettingsController::class, 'updateBootOrder']);
                    Route::get('/hardware/serial-console', [Admin\Servers\SettingsController::class, 'getSerialConsole']);
                    Route::post('/hardware/serial-console', [Admin\Servers\SettingsController::class, 'enableSerialConsole']);
                    Route::get('/hardware/display-console', [Admin\Servers\SettingsController::class, 'getDisplayConsole']);
                    Route::post('/hardware/display-console', [Admin\Servers\SettingsController::class, 'enableDisplayConsole']);
                    Route::get('/hardware/isos', [Admin\Servers\SettingsController::class, 'getMedia']);
                    Route::get('/hardware/media', [Admin\Servers\SettingsController::class, 'getMountedMedia']);
                    Route::delete('/hardware/media/{drive}', [Admin\Servers\SettingsController::class, 'ejectMedia']);
                    // The ISO library is panel-wide; see the client route for why this
                    // cannot scope through the server.
                    Route::post('/hardware/isos/{iso}/mount', [Admin\Servers\SettingsController::class, 'mountMedia'])
                        ->withoutScopedBindings();
                    Route::post('/hardware/isos/{iso}/unmount', [Admin\Servers\SettingsController::class, 'unmountMedia'])
                        ->withoutScopedBindings();
                    Route::get('/network', [Admin\Servers\SettingsController::class, 'getNetworkSettings']);
                    Route::put('/network', [Admin\Servers\SettingsController::class, 'updateNetworkSettings']);
                    Route::get('/auth', [Admin\Servers\SettingsController::class, 'getAuthSettings']);
                    Route::put('/auth', [Admin\Servers\SettingsController::class, 'updateAuthSettings']);
                });
            });
        }
        );
});

Route::prefix('/address-block-groups')->group(function (): void {
    Route::get('/', [Admin\AddressBlockGroupController::class, 'index']);
    Route::get('/summary', [Admin\AddressBlockGroupController::class, 'summary']);
    Route::get('/addresses', [Admin\AddressController::class, 'search']);
    Route::post('/', [Admin\AddressBlockGroupController::class, 'store']);

    Route::prefix('/{address_block_group}')->group(function (): void {
        Route::get('/', [Admin\AddressBlockGroupController::class, 'show']);
        Route::put('/', [Admin\AddressBlockGroupController::class, 'update']);
        Route::delete('/', [Admin\AddressBlockGroupController::class, 'destroy']);
        Route::get('/compatible-servers', [Admin\AddressBlockGroupController::class, 'getCompatibleServers']);
        Route::get('/nodes', [Admin\AddressBlockGroupController::class, 'getAttachedNodes']);
        Route::post('/nodes', [Admin\AddressBlockGroupController::class, 'attachNode']);
        Route::delete('/nodes/{node}', [Admin\AddressBlockGroupController::class, 'detachNode']);

        Route::get('/address-blocks', [Admin\AddressBlockController::class, 'index']);
        Route::post('/address-blocks', [Admin\AddressBlockController::class, 'store']);
        Route::prefix('/address-blocks/{address_block}')->group(function (): void {
            Route::get('/', [Admin\AddressBlockController::class, 'show']);
            Route::put('/', [Admin\AddressBlockController::class, 'update']);
            Route::delete('/', [Admin\AddressBlockController::class, 'destroy']);
            Route::post('/move', [Admin\AddressBlockController::class, 'move']);

            Route::get('/addresses', [Admin\AddressController::class, 'index']);
            Route::post('/addresses/generate', [Admin\AddressController::class, 'generate']);
            Route::post('/addresses/bulk', [Admin\AddressController::class, 'bulk']);
            Route::get('/addresses/map', [Admin\AddressController::class, 'map']);
            Route::post('/addresses/reserve', [Admin\AddressController::class, 'reserve']);
            Route::post('/addresses/assign', [Admin\AddressController::class, 'assign']);
            Route::patch('/addresses/{address}', [Admin\AddressController::class, 'update']);
            Route::delete('/addresses/{address}/reserve', [Admin\AddressController::class, 'unreserve']);
            Route::delete('/addresses/{address}', [Admin\AddressController::class, 'destroy']);
        });
    });
});

/*
|--------------------------------------------------------------------------
| ISO Library Routes
|--------------------------------------------------------------------------
|
| Endpoint: /api/admin/isos
|
| Panel-wide rather than per node. An ISO is a name, a source and a hash; which
| nodes hold a copy is settled when someone mounts it, not when it is added.
|
*/
// A POST, so it takes `isos.manage`: it has a node fetch the link.
Route::post('/isos/query-remote-file', [Admin\ISOs\ISOController::class, 'queryLink']);
Route::post('/isos/uploads', [Admin\ISOs\ISOUploadController::class, 'store']);
Route::prefix('/isos/uploads/{image_upload}')->group(function (): void {
    Route::get('/', [Admin\ISOs\ISOUploadController::class, 'show']);
    Route::put('/', [Admin\ISOs\ISOUploadController::class, 'append']);
    Route::post('/finalize', [Admin\ISOs\ISOUploadController::class, 'finalize']);
    Route::delete('/', [Admin\ISOs\ISOUploadController::class, 'destroy']);
});
Route::resource('/isos', Admin\ISOs\ISOController::class)
    ->only(['index', 'store', 'show', 'update', 'destroy']);

/*
|--------------------------------------------------------------------------
| Image Routes
|--------------------------------------------------------------------------
|
| Endpoint: /api/admin/image-groups
|
| Three levels, because the bytes and the settings have different lifecycles: a
| group is how the OS picker is organized, a definition is the hardware profile
| and never changes when an image is rebuilt, and a version is one build's disks.
|
*/
Route::prefix('/images')->group(function (): void {
    // What Proxmox itself accepts, for the hardware form to build itself from.
    Route::get('/schema', Admin\Images\ImageSchemaController::class);

    // A published catalog, browsed and copied from. Read-only on the
    // catalog's side: an import leaves an ordinary definition behind.
    Route::get('/registry', [Admin\Images\ImageRegistryController::class, 'index']);
    Route::post('/registry/imports', [Admin\Images\ImageRegistryController::class, 'store']);

    /*
    | Uploads are opened, appended to, and finished, because a disk image does
    | not fit in one request -- Cloudflare rejects a body over 100 MB on most
    | plans, and a dropped connection through a single POST costs the whole
    | multi-gigabyte transfer instead of one chunk.
    */
    Route::post('/uploads', [Admin\Images\ImageUploadController::class, 'store']);

    Route::prefix('/uploads/{image_upload}')->group(function (): void {
        Route::get('/', [Admin\Images\ImageUploadController::class, 'show']);
        Route::put('/', [Admin\Images\ImageUploadController::class, 'append']);
        Route::post('/finalize', [Admin\Images\ImageUploadController::class, 'finalize']);
        Route::delete('/', [Admin\Images\ImageUploadController::class, 'destroy']);
    });
});

Route::prefix('/image-groups')->group(function (): void {
    Route::get('/', [Admin\Images\ImageGroupController::class, 'index']);
    Route::post('/', [Admin\Images\ImageGroupController::class, 'store']);

    Route::prefix('/{image_group}')->group(function (): void {
        Route::get('/', [Admin\Images\ImageGroupController::class, 'show']);
        Route::put('/', [Admin\Images\ImageGroupController::class, 'update']);
        Route::delete('/', [Admin\Images\ImageGroupController::class, 'destroy']);

        Route::resource('/images', Admin\Images\ImageDefinitionController::class)
            ->parameters(['images' => 'image_definition'])
            ->only(['index', 'store', 'show', 'update', 'destroy']);

        Route::resource(
            '/images.versions',
            Admin\Images\ImageVersionController::class,
        )
            ->parameters(['images' => 'image_definition', 'versions' => 'image_version'])
            ->only(['index', 'store', 'show', 'update', 'destroy']);
    });
});

/*
|--------------------------------------------------------------------------
| Provisioner Routes
|--------------------------------------------------------------------------
|
| Endpoint: /api/admin/provisioners
|
| Scripts that run inside a server on its first boot. They are attached to
| images, through the image definition's `provisioner_uuids`, or from the
| provisioner's side through `/provisioners/{provisioner}/images`.
|
*/
Route::resource('provisioners', Admin\ProvisionerController::class)
    ->only(['index', 'show', 'store', 'update', 'destroy']);
Route::get('/provisioners/{provisioner}/images', [Admin\ProvisionerImageController::class, 'index']);
Route::put('/provisioners/{provisioner}/images', [Admin\ProvisionerImageController::class, 'update']);

/*
|--------------------------------------------------------------------------
| Admin Role Routes
|--------------------------------------------------------------------------
|
| Endpoint: /api/admin/admin-roles
|
| What an operator account may reach. Governed by the `users` permission
| resource -- assigning a role is part of managing accounts -- but authoring one
| is gated further, to a full administrator, inside AdminRoleFormRequest.
|
*/
Route::resource('admin-roles', Admin\AdminRoleController::class)
    ->parameters(['admin-roles' => 'admin_role'])
    ->only(['index', 'show', 'store', 'update', 'destroy']);

/*
|--------------------------------------------------------------------------
| User Controller Routes
|--------------------------------------------------------------------------
|
| Endpoint: /api/admin/users
|
| Every write on one account carries `can:administer,user`, so an admin can't change, suspend,
| delete, invite or sign in as an account whose role reaches further than its own, or take its
| credentials away, and a token can't reach past its abilities. See App\Policies\UserPolicy.
| Reads stay open to `users.read`.
| tests/Feature/Admin/UserCeilingTest.php fails for a write route added here without it.
|
*/
Route::resource('users', Admin\UserController::class)
    ->only(['index', 'show', 'store', 'update', 'destroy'])
    ->middlewareFor(['update', 'destroy'], 'can:administer,user');

Route::prefix('/users/{user}')->middleware('can:administer,user')->group(function (): void {
    Route::post('/generate-sso-token', [Admin\UserController::class, 'getSSOToken']);

    // Re-issuing invalidates whatever link was outstanding, so "resend" and "revoke, then send a
    // new one" are the same operation — which is what makes a forwarded link recoverable.
    Route::post('/invite', [Admin\UserController::class, 'invite']);
    Route::delete('/invite', [Admin\UserController::class, 'revokeInvite']);

    // The account and every server it owns. See App\Services\Users\UserSuspensionService.
    Route::post('/suspend', [Admin\UserController::class, 'suspend']);
    Route::post('/unsuspend', [Admin\UserController::class, 'unsuspend']);
});

/*
 * One account's credentials, from the admin side: list them, and take them away.
 *
 * Every nested id is scope-bound to `{user}` (the group's `scopeBindings()`), so a key belonging
 * to someone else 404s without the controller checking. `apiKey` scopes through the `apiKeys`
 * relation, which excludes application tokens — see App\Models\User::apiKeys(). `passkey` has an
 * explicit binder, which scoped binding skips, so its controller checks the owner itself.
 */
Route::prefix('/users/{user}')->group(function (): void {
    Route::get('/api-keys', [Admin\UserCredentialController::class, 'apiKeys']);
    Route::get('/ssh-keys', [Admin\UserCredentialController::class, 'sshKeys']);
    Route::get('/passkeys', [Admin\UserCredentialController::class, 'passkeys']);
    Route::get('/sessions', [Admin\UserCredentialController::class, 'sessions']);
    Route::get('/oauth-connections', [Admin\UserCredentialController::class, 'oauthConnections']);

    Route::middleware('can:administer,user')->group(function (): void {
        Route::delete('/api-keys/{apiKey}', [Admin\UserCredentialController::class, 'destroyApiKey']);
        Route::delete('/ssh-keys/{sshKey}', [Admin\UserCredentialController::class, 'destroySshKey']);
        Route::delete('/passkeys/{passkey}', [Admin\UserCredentialController::class, 'destroyPasskey']);
        Route::delete('/sessions', [Admin\UserCredentialController::class, 'destroySessions']);
        Route::delete('/sessions/{sessionRecord}', [Admin\UserCredentialController::class, 'destroySession']);
        Route::delete(
            '/oauth-connections/{oauthConnection}',
            [Admin\UserCredentialController::class, 'destroyOauthConnection'],
        );
        Route::delete('/two-factor', [Admin\UserCredentialController::class, 'destroyTwoFactor']);
    });
});

/*
|--------------------------------------------------------------------------
| Anchor Controller Routes
|--------------------------------------------------------------------------
|
| Endpoint: /api/admin/anchors
|
*/

Route::prefix('/anchors')->group(function (): void {
    /*
     * Declared before any /{id} group: registered after one, "enrollment-keys"
     * would be matched as a route key and 404 on binding.
     */
    Route::prefix('/enrollment-keys')->group(function (): void {
        Route::get('/', [Admin\AnchorEnrollmentKeyController::class, 'index']);
        Route::post('/', [Admin\AnchorEnrollmentKeyController::class, 'store']);
        Route::patch('/{enrollment_key}', [Admin\AnchorEnrollmentKeyController::class, 'update']);
        Route::post('/{enrollment_key}/revoke', [Admin\AnchorEnrollmentKeyController::class, 'revoke']);
        Route::delete('/{enrollment_key}', [Admin\AnchorEnrollmentKeyController::class, 'destroy']);
    });

    Route::get('/panel-key', [Admin\AnchorPanelKeyController::class, 'show']);
});

/*
|--------------------------------------------------------------------------
| Relay Controller Routes
|--------------------------------------------------------------------------
|
| Endpoint: /api/admin/relays
|
| The part of an Anchor deployment that is not a node: a shared public endpoint
| console sessions are routed through. An agent is not addressable here — it is
| the node it runs on.
|
*/
Route::prefix('/relays')->group(function (): void {
    Route::get('/', [Admin\RelayController::class, 'index']);
    Route::post('/', [Admin\RelayController::class, 'store']);

    Route::prefix('/{relay}')->group(function (): void {
        Route::get('/', [Admin\RelayController::class, 'show']);
        Route::put('/', [Admin\RelayController::class, 'update']);
        Route::delete('/', [Admin\RelayController::class, 'destroy']);
        Route::post('/enrollment', [Admin\RelayController::class, 'enrollment']);
    });
});

/*
|--------------------------------------------------------------------------
| Panel Settings Routes
|--------------------------------------------------------------------------
|
| Endpoint: /api/admin/settings/*
|
| Panel-wide defaults, one section per route — the same split the admin
| Settings screen's sidebar sub-nav uses.
|
*/
Route::prefix('/settings')->group(function (): void {
    Route::get(
        '/bandwidth',
        [Admin\Settings\BandwidthSettingsController::class, 'show'],
    );
    Route::put(
        '/bandwidth',
        [Admin\Settings\BandwidthSettingsController::class, 'update'],
    );

    Route::get(
        '/nameservers',
        [Admin\Settings\NameserverSettingsController::class, 'show'],
    );
    Route::put(
        '/nameservers',
        [Admin\Settings\NameserverSettingsController::class, 'update'],
    );

    Route::get(
        '/anchor',
        [Admin\Settings\AnchorSettingsController::class, 'show'],
    );
    Route::put(
        '/anchor',
        [Admin\Settings\AnchorSettingsController::class, 'update'],
    );

    Route::get(
        '/account',
        [Admin\Settings\AccountSettingsController::class, 'show'],
    );
    Route::put(
        '/account',
        [Admin\Settings\AccountSettingsController::class, 'update'],
    );

    Route::get(
        '/permissions',
        [Admin\Settings\PermissionSettingsController::class, 'show'],
    );
    Route::put(
        '/permissions',
        [Admin\Settings\PermissionSettingsController::class, 'update'],
    );

    Route::get(
        '/mail',
        [Admin\Settings\MailSettingsController::class, 'show'],
    );
    Route::put(
        '/mail',
        [Admin\Settings\MailSettingsController::class, 'update'],
    );
    // Sends through the *submitted* body rather than what is stored, so credentials can be
    // proven before they are saved. POST because it has a side effect and is not idempotent.
    Route::post(
        '/mail/test',
        [Admin\Settings\MailSettingsController::class, 'test'],
    );
    Route::post(
        '/mail/skip',
        [Admin\Settings\MailSettingsController::class, 'skip'],
    );

    Route::get(
        '/oauth',
        [Admin\Settings\OAuthSettingsController::class, 'show'],
    );
    Route::put(
        '/oauth',
        [Admin\Settings\OAuthSettingsController::class, 'update'],
    );

    Route::get(
        '/telemetry',
        [Admin\Settings\TelemetrySettingsController::class, 'show'],
    );
    Route::put(
        '/telemetry',
        [Admin\Settings\TelemetrySettingsController::class, 'update'],
    );
    // The exact report the daily job would send now. Read-only: nothing is reset by viewing it.
    Route::get(
        '/telemetry/report',
        [Admin\Settings\TelemetrySettingsController::class, 'report'],
    );
});

/*
|--------------------------------------------------------------------------
| Webhook Routes
|--------------------------------------------------------------------------
|
| Endpoint: /api/admin/webhooks
|
| Addresses the panel POSTs events to, and what it sent each one. Governed by
| the `settings` permission resource: a webhook receives every audit entry it
| subscribes to, logins included, so it is panel configuration rather than a
| surface of its own.
|
*/
Route::prefix('/webhooks')->group(function (): void {
    // Before /{webhook}, or "events" would be taken for a webhook's uuid.
    Route::get('/events', [Admin\WebhookController::class, 'events']);
    Route::get('/', [Admin\WebhookController::class, 'index']);
    Route::post('/', [Admin\WebhookController::class, 'store']);

    Route::prefix('/{webhook}')->group(function (): void {
        Route::get('/', [Admin\WebhookController::class, 'show']);
        Route::put('/', [Admin\WebhookController::class, 'update']);
        Route::delete('/', [Admin\WebhookController::class, 'destroy']);
        Route::post('/test', [Admin\WebhookController::class, 'test']);
        Route::get('/deliveries', [Admin\WebhookDeliveryController::class, 'index']);
        Route::get('/deliveries/{delivery}', [Admin\WebhookDeliveryController::class, 'show']);
        Route::post('/deliveries/{delivery}/redeliver', [Admin\WebhookDeliveryController::class, 'redeliver']);
    });
});

/*
|--------------------------------------------------------------------------
| API Token Controller Routes
|--------------------------------------------------------------------------
|
| Endpoint: /api/admin/tokens
|
| Session-only: managing the panel-wide API tokens must never be possible
| with an API token itself, so this is gated behind DenyApiTokenAccess even
| though the rest of this file is also served to the token API.
|
| Changing one needs a confirmed identity as well, like an account's own API
| keys: a token outlives the session that made it, and taking an allowlist off
| one opens it up.
|
*/
Route::middleware(DenyApiTokenAccess::class)->group(function (): void {
    Route::resource('tokens', Admin\TokenController::class)->only(['index']);
    Route::resource('tokens', Admin\TokenController::class)
        ->only(['store', 'update', 'destroy'])
        ->where(['token' => '[0-9]{1,18}'])
        ->middleware(RequireIdentityConfirmation::class);
});

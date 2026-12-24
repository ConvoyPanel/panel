<?php

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Symfony\Component\Finder\Finder;

/*
 * Every panel and client route has a caller in the frontend.
 *
 * The frontend was rebuilt one screen at a time, and endpoints the old one called -- deleting a
 * server, restoring a backup, renaming a server, deleting a node -- went without a button for
 * over a year, because nothing failed. This turns a route with no caller into a failing build:
 * add the UI that calls it, or list it below with the reason it has none.
 *
 * A caller is a Wayfinder import of the controller, used as `Controller.method` (or called or
 * indexed directly, for an invokable controller) in `resources/scripts`.
 */

/** Routes with no caller in the UI on purpose, keyed `Namespace\Controller@method`. */
const ROUTES_WITHOUT_A_CALLER = [
    // A single record the list already returns in full, so no screen fetches it on its own.
    'Admin\AdminRoleController@show' => 'the role list carries it',
    'Admin\BackupPolicyController@show' => 'the policy list carries it',
    'Admin\FirewallPolicyController@show' => 'the policy list carries it',
    'Admin\ISOs\ISOController@show' => 'the ISO list carries it',
    'Admin\Images\ImageGroupController@show' => 'the image group list carries it',
    'Admin\Images\ImageDefinitionController@show' => 'the image list carries it',
    'Admin\Images\ImageVersionController@show' => 'the version list carries it',
    'Admin\ProvisionerController@show' => 'the provisioner list carries it',
    'Admin\RelayController@show' => 'the relay list carries it',
    'Admin\ServerPresetController@show' => 'the preset list carries it',
    'Admin\WebhookDeliveryController@show' => 'the delivery list carries it',

    // For billing systems. No screen shows the months before this one.
    'Admin\ServerBandwidthController@index' => 'Application API',
    'Admin\ServerBandwidthController@show' => 'Application API',
    'Client\Servers\BandwidthController@__invoke' => 'Client API',

    // A failed install is started again with its form, which sends a password along.
    'Client\Servers\ServerController@retryInstallation' => 'the install form does it',

    // Read through another response on the screens that show them.
    'Admin\Nodes\VlanController@index' => 'each network interface carries its VLANs',

    // The Application API's copies of the client server endpoints. The admin server page links
    // to the server's client pages, which call the client routes.
    'Admin\Servers\BackupController@index' => 'Application API',
    'Admin\Servers\BackupController@store' => 'Application API',
    'Admin\Servers\BackupController@restore' => 'Application API',
    'Admin\Servers\BackupController@destroy' => 'Application API',
    'Admin\Servers\ConsoleController@createConsoleSession' => 'Application API',
    'Admin\Servers\DeploymentController@retryInstallation' => 'Application API',
    'Admin\Servers\FirewallController@options' => 'Application API',
    'Admin\Servers\FirewallController@updateOptions' => 'Application API',
    'Admin\Servers\FirewallController@index' => 'Application API',
    'Admin\Servers\FirewallController@store' => 'Application API',
    'Admin\Servers\FirewallController@update' => 'Application API',
    'Admin\Servers\FirewallController@move' => 'Application API',
    'Admin\Servers\FirewallController@destroy' => 'Application API',
    'Admin\Servers\PortForwardController@index' => 'Application API',
    'Admin\Servers\PortForwardController@store' => 'Application API',
    'Admin\Servers\PortForwardController@update' => 'Application API',
    'Admin\Servers\PortForwardController@destroy' => 'Application API',
    'Admin\Servers\FirewallController@refs' => 'Application API',
    'Admin\Servers\FirewallController@macros' => 'Application API',
    'Admin\Servers\FirewallController@log' => 'Application API',
    'Admin\Servers\SubuserController@index' => 'Application API',
    'Admin\Servers\BackupController@update' => 'Application API',
    'Admin\Servers\SubuserController@store' => 'Application API',
    'Admin\Servers\SubuserController@update' => 'Application API',
    'Admin\Servers\SubuserController@destroy' => 'Application API',
    'Admin\Servers\SettingsController@previewReinstall' => 'Application API',
    'Admin\Servers\SettingsController@reinstall' => 'Application API',
    'Admin\Servers\SettingsController@cancelReinstall' => 'Application API',
    'Admin\Servers\SettingsController@getStorage' => 'Application API',
    'Admin\Servers\SettingsController@updateBootOrder' => 'Application API',
    'Admin\Servers\SettingsController@getSerialConsole' => 'Application API',
    'Admin\Servers\SettingsController@enableSerialConsole' => 'Application API',
    'Admin\Servers\SettingsController@getDisplayConsole' => 'Application API',
    'Admin\Servers\SettingsController@enableDisplayConsole' => 'Application API',
    'Admin\Servers\SettingsController@getMedia' => 'Application API',
    'Admin\Servers\SettingsController@mountMedia' => 'Application API',
    'Admin\Servers\SettingsController@unmountMedia' => 'Application API',
    'Admin\Servers\SettingsController@getMountedMedia' => 'Application API',
    'Admin\Servers\SettingsController@ejectMedia' => 'Application API',
    'Admin\Servers\SettingsController@getNetworkSettings' => 'Application API',
    'Admin\Servers\SettingsController@updateNetworkSettings' => 'Application API',
    'Admin\Servers\SettingsController@getAuthSettings' => 'Application API',
    'Admin\Servers\SettingsController@updateAuthSettings' => 'Application API',
];

/**
 * The panel and client routes, keyed `Namespace\Controller@method` relative to
 * `App\Http\Controllers`.
 *
 * @return list<string>
 */
function panelRouteActions(): array
{
    return collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route) => Str::startsWith($route->uri(), ['api/admin/', 'api/client/v1/']))
        ->map(fn (RoutingRoute $route) => Str::after($route->getActionName(), 'App\\Http\\Controllers\\'))
        ->filter(fn (string $action) => Str::startsWith($action, ['Admin\\', 'Client\\']))
        ->map(fn (string $action) => Str::contains($action, '@') ? $action : "{$action}@__invoke")
        ->unique()
        ->values()
        ->all();
}

/**
 * Every controller action the frontend calls through Wayfinder, in the same keys.
 *
 * @return array<string, true>
 */
function frontendRouteActions(): array
{
    $called = [];
    $prefix = '@/wayfinder/actions/App/Http/Controllers/';

    $files = Finder::create()
        ->files()
        ->in(resource_path('scripts'))
        ->exclude('wayfinder')
        ->name(['*.ts', '*.tsx'])
        ->notName(['*.gen.ts', '*.d.ts']);

    foreach ($files as $file) {
        $source = $file->getContents();

        preg_match_all(
            "#import\s+(\w+)\s+from\s+'".preg_quote($prefix, '#')."([^']+)'#",
            $source,
            $defaults,
            PREG_SET_ORDER,
        );

        foreach ($defaults as [, $alias, $path]) {
            $controller = str_replace('/', '\\', $path);

            preg_match_all('#\b'.preg_quote($alias, '#').'(?:\.(\w+)|\s*[\[(])#', $source, $uses, PREG_SET_ORDER);

            foreach ($uses as $use) {
                $method = $use[1] ?? '';

                // `.url()` and the bracket and call forms are how an invokable controller is used.
                if ($method === '' || $method === 'url' || $method === 'definition') {
                    $method = '__invoke';
                }

                $called["{$controller}@{$method}"] = true;
            }
        }

        preg_match_all(
            "#import\s*\{([^}]*)\}\s*from\s+'".preg_quote($prefix, '#')."([^']+)'#",
            $source,
            $named,
            PREG_SET_ORDER,
        );

        foreach ($named as [, $names, $path]) {
            $controller = str_replace('/', '\\', $path);

            foreach (preg_split('#\s*,\s*#', trim($names)) as $name) {
                $method = trim(Str::before($name, ' as '));

                if ($method !== '') {
                    $called["{$controller}@{$method}"] = true;
                }
            }
        }
    }

    return $called;
}

it('calls every panel and client route from the frontend', function () {
    $called = frontendRouteActions();

    $uncalled = collect(panelRouteActions())
        ->reject(fn (string $action) => isset($called[$action]))
        ->reject(fn (string $action) => array_key_exists($action, ROUTES_WITHOUT_A_CALLER))
        ->sort()
        ->values()
        ->all();

    expect($uncalled)->toBe([]);
});

it('lists only routes that exist and still have no caller', function () {
    $routes = array_flip(panelRouteActions());
    $called = frontendRouteActions();

    $stale = collect(array_keys(ROUTES_WITHOUT_A_CALLER))
        ->filter(fn (string $action) => ! isset($routes[$action]) || isset($called[$action]))
        ->values()
        ->all();

    expect($stale)->toBe([]);
});

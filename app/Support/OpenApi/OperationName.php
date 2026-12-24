<?php

namespace App\Support\OpenApi;

use Illuminate\Support\Str;

/**
 * Names an endpoint after its method and path: `GET /servers/{server}/backups` is "List a
 * server's backups". ReferenceCatalog names the ones that do something else.
 */
final class OperationName
{
    /** What a path segment is called where its own words aren't it. */
    private const NAMES = [
        'address-block-groups' => 'address pool',
        'address-blocks' => 'address block',
        'api-keys' => 'API token',
        'audit-logs' => 'audit log entry',
        'enrollment-keys' => 'enrollment key',
        'image-groups' => 'image group',
        'isos' => 'ISO',
        'oauth-connections' => 'linked sign-in',
        'rules' => 'firewall rule',
        'server-presets' => 'server preset',
        'ssh-keys' => 'SSH key',
        'vlans' => 'VLAN',
    ];

    public static function for(string $method, string $path): string
    {
        $segments = explode('/', trim($path, '/'));
        $last = (string) end($segments);
        $isOne = str_starts_with($last, '{');
        $resource = $isOne ? (string) prev($segments) : $last;
        $name = self::NAMES[$resource] ?? Str::lower(Str::headline(Str::singular($resource)));

        if (in_array('settings', $segments, true)) {
            return ($method === 'GET' ? 'Get' : 'Change').' the '.Str::lower(Str::headline($last)).' settings';
        }

        // Neither a collection nor one of its items: `/overview`.
        if (! $isOne && Str::plural($resource) !== $resource) {
            return ($method === 'GET' ? 'Get' : 'Change').' the '.Str::lower(Str::headline($resource));
        }

        return match ($method) {
            'GET' => $isOne ? 'Get '.self::a($name) : 'List '.self::owner($segments).self::plural($name),
            'POST' => 'Create '.self::a($name),
            'DELETE' => 'Delete '.self::a($name),
            default => 'Update '.self::a($name),
        };
    }

    /**
     * @param  list<string>  $segments
     */
    private static function owner(array $segments): string
    {
        $parent = $segments[count($segments) - 3] ?? null;

        // Not below an item, or below a group that says nothing about what is in it.
        if ($parent === null || ! str_starts_with($segments[count($segments) - 2], '{')) {
            return '';
        }

        return self::a(self::NAMES[$parent] ?? Str::lower(Str::headline(Str::singular($parent))))."'s ";
    }

    /** `Str::plural()` answers a name in capitals in capitals: ISOS. */
    private static function plural(string $name): string
    {
        return preg_match('/[A-Z]$/', $name) === 1 ? $name.'s' : Str::plural($name);
    }

    private static function a(string $name): string
    {
        return (preg_match('/^(?:[aeio]|SSH|API|ISO)/', $name) === 1 ? 'an ' : 'a ').$name;
    }
}

<?php

namespace App\Rules;

use App\Models\Node;
use App\Services\Anchor\AnchorSchemaService;
use App\Services\Images\OsProfiles;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Checks a hardware overlay against Proxmox's own parameter schema.
 *
 * The point is to move the failure from first power-on to submit. A wrong
 * `scsihw` is not a config that merely looks odd -- it is a guest that cannot
 * find its root disk, which surfaces minutes later as `0x7B` on Windows or an
 * initramfs prompt on Linux, long after whoever typed it has moved on.
 *
 * Two kinds of rejection, and the second matters as much as the first:
 * a key Proxmox does not accept, and a key the panel composes itself. Letting
 * an admin set `vmid` or `scsi0` by hand would mean an overlay silently
 * overwriting the disk the image is being imported into.
 */
class ValidHardwareProfile implements ValidationRule
{
    /**
     * Slots and identity the build owns. Written by the create call from the
     * server's own plan, so an overlay naming them is always a mistake.
     *
     * `ciuser` is not one of them. The panel never sets it: it belongs to the
     * image, which knows which account its password and keys are for. Without
     * it, cloud-init gives them to the distro's default user (`debian`,
     * `ubuntu`, ...) and `root` keeps no password.
     */
    public const COMPUTED_PATTERN = '/^(?:scsi|ide|sata|virtio|net|efidisk|tpmstate|unused|ipconfig)\d+$/';

    public const COMPUTED_KEYS = [
        'vmid', 'cores', 'memory', 'sockets', 'name', 'ostype',
        'citype', 'cipassword', 'cicustom', 'sshkeys',
        'nameserver', 'searchdomain', 'archive', 'start',
    ];

    public function __construct(private ?Node $node = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_null($value)) {
            return;
        }

        if (! is_array($value)) {
            $fail(__('The hardware profile must be an object of Proxmox settings.'));

            return;
        }

        $schema = app(AnchorSchemaService::class)->forNode($this->node);

        foreach ($value as $key => $setting) {
            if (in_array($key, OsProfiles::META_KEYS, true)) {
                $this->checkSlot($key, $setting, $fail);

                continue;
            }

            // Not a slot and not a Proxmox parameter: a TPM version, which the
            // create call turns into a freshly allocated `tpmstate0` volume.
            if (in_array($key, OsProfiles::SYNTHESIZED_KEYS, true)) {
                $this->checkTpmVersion($key, $setting, $fail);

                continue;
            }

            // `net[n]` is the panel's as much as `net0` is.
            $numbered = str_ends_with((string) $key, '[n]') ? substr((string) $key, 0, -3).'0' : (string) $key;

            if (in_array($key, self::COMPUTED_KEYS, true) || preg_match(self::COMPUTED_PATTERN, $numbered)) {
                $fail(__('The panel sets `:key` itself when the server is built; it cannot be part of the profile.', ['key' => $key]));

                continue;
            }

            // Proxmox's own name for a family of numbered settings, which it
            // never accepts as a key.
            if ($numbered !== (string) $key) {
                $fail(__("`:key` isn't a setting of its own. Use a numbered one, such as `:numbered`.", ['key' => $key, 'numbered' => $numbered]));

                continue;
            }

            $definition = self::definitionFor((string) $key, $schema);

            if (is_null($definition)) {
                $fail(__('Proxmox does not accept a `:key` setting when creating a guest.', ['key' => $key]));

                continue;
            }

            $this->checkAgainstSchema($key, $setting, $definition, $fail);
        }
    }

    /**
     * The schema entry for a key. Proxmox lists a numbered setting once, as
     * `serial[n]`, and accepts it as `serial0`, `serial1` and so on, so a key
     * ending in a number falls back to that entry.
     *
     * @param  array<string, array<string, mixed>>  $schema
     * @return array<string, mixed>|null
     */
    private static function definitionFor(string $key, array $schema): ?array
    {
        if (array_key_exists($key, $schema)) {
            return $schema[$key];
        }

        $family = preg_replace('/\d+$/', '[n]', $key);

        return $family !== $key ? ($schema[$family] ?? null) : null;
    }

    /**
     * The meta keys name a slot rather than carrying a Proxmox value, because
     * the storage half of the argument is not known until build time.
     */
    private function checkSlot(string $key, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! preg_match('/^(?:scsi|ide|sata|virtio)\d+$/', $value)) {
            $fail(__('`:key` must name a disk slot, such as `scsi0` or `ide2`.', ['key' => $key]));
        }
    }

    /**
     * The versions Proxmox's `tpmstate0` accepts. Not read from the schema,
     * because the schema has no `tpm` key to read it from.
     */
    private function checkTpmVersion(string $key, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! in_array($value, ['v1.2', 'v2.0'], true)) {
            $fail(__('`:key` must be `v1.2` or `v2.0`.', ['key' => $key]));
        }
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private function checkAgainstSchema(string $key, mixed $value, array $definition, Closure $fail): void
    {
        $enum = $definition['enum'] ?? null;

        if (is_array($enum) && ! in_array((string) $value, array_map('strval', $enum), true)) {
            $fail(__('`:key` must be one of: :enum.', ['key' => $key, 'enum' => implode(', ', $enum)]));

            return;
        }

        // Proxmox's booleans arrive as 0/1 as often as true/false, and its
        // integers as numeric strings, so this checks what the value *means*
        // rather than what PHP happens to have decoded it as.
        match ($definition['type'] ?? 'string') {
            'boolean' => in_array($value, [true, false, 0, 1, '0', '1'], true)
                || $fail(__('`:key` must be true or false.', ['key' => $key])),
            'integer', 'number' => is_numeric($value)
                || $fail(__('`:key` must be a number.', ['key' => $key])),
            default => is_scalar($value)
                || $fail(__('`:key` must be a single value, not a list.', ['key' => $key])),
        };
    }
}

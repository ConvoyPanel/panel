<?php

namespace Convoy\Rules;

use Closure;
use Convoy\Models\Node;
use Convoy\Repositories\Proxmox\Server\ProxmoxConfigRepository;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Proxmox writes a Windows VM's cipassword into its cloud-init user-data as
 * plain, unquoted YAML (`password: <value>`). A password YAML can't read that
 * way makes the whole document unreadable, and cloudbase-init then skips it,
 * hostname included. Every other ostype gets a hash, which is always safe.
 *
 * Proxmox is only asked for the ostype when the password could break it.
 */
class WindowsSafePassword implements ValidationRule
{
    /**
     * Characters that start something other than a plain value in YAML: a
     * tag, alias, anchor, quote, block scalar or flow collection, or one of
     * YAML's reserved characters.
     */
    private const UNSAFE_FIRST = '!"%&\'*,>@[]`{|}';

    /**
     * @param Closure(): (array{0: Node, 1: int}|null) $vm the node and VMID the
     *        password is for: the VM itself, or the template it's cloned from.
     *        Null when there's nothing to check yet.
     */
    public function __construct(private Closure $vm)
    {
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ($problem = self::problem($value)) === null) {
            return;
        }

        $vm = ($this->vm)();

        if ($vm === null) {
            return;
        }

        [$node, $vmid] = $vm;

        $ostype = app(ProxmoxConfigRepository::class)->setNode($node)->getOsType($vmid);

        if (self::isWindows($ostype)) {
            $fail($problem);
        }
    }

    /**
     * Why `password: <value>` wouldn't parse, or null when it would. Checked
     * against PyYAML, which cloudbase-init uses, with and without libyaml.
     * YAML skips the spaces after "password:", so a password's own leading
     * spaces don't count; a "#" there starts a comment, which still parses.
     */
    private static function problem(string $password): ?string
    {
        if (str_contains($password, "\x7F")) {
            return __('validation.password.windows.delete');
        }

        if (str_contains($password, ': ') || str_ends_with($password, ':')) {
            return __('validation.password.windows.colon');
        }

        $start = ltrim($password, ' ');

        if ($start !== '' && str_contains(self::UNSAFE_FIRST, $start[0])) {
            return __('validation.password.windows.start', ['symbol' => $start[0]]);
        }

        // "=" and "<<" alone are YAML 1.1's value and merge keys, which
        // PyYAML's safe loader refuses.
        if (preg_match('/^([-?:=]|<<)( |$)/', $start, $match) === 1) {
            return __('validation.password.windows.start_space', ['symbol' => $match[1]]);
        }

        return null;
    }

    /**
     * The ostypes Proxmox stores the password in plain text for
     * (PVE::QemuServer::Helpers::windows_version).
     */
    private static function isWindows(?string $ostype): bool
    {
        return in_array($ostype, ['wxp', 'w2k', 'w2k3', 'w2k8', 'wvista'], true)
            || preg_match('/^win\d+$/', (string) $ostype) === 1;
    }
}

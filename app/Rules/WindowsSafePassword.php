<?php

namespace Convoy\Rules;

use Closure;
use Convoy\Models\Node;
use Convoy\Repositories\Proxmox\Server\ProxmoxConfigRepository;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Proxmox writes a Windows VM's cipassword into its cloud-init user-data as
 * plain, unquoted YAML (`password: <value>`). A password YAML can't read that
 * way -- one starting with a symbol, or holding ": " -- makes the whole
 * document unreadable, and cloudbase-init then skips it, hostname included.
 * Every other ostype gets a hash, which is always safe.
 *
 * Proxmox is only asked for the ostype when the password could break it.
 */
class WindowsSafePassword implements ValidationRule
{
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
        if (! is_string($value) || preg_match('/^[a-zA-Z0-9][^:]*$/', $value) === 1) {
            return;
        }

        $vm = ($this->vm)();

        if ($vm === null) {
            return;
        }

        [$node, $vmid] = $vm;

        $ostype = app(ProxmoxConfigRepository::class)->setNode($node)->getOsType($vmid);

        if (self::isWindows($ostype)) {
            $fail(__('validation.password.windows'));
        }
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

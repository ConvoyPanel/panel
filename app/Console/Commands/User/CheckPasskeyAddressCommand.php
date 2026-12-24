<?php

namespace App\Console\Commands\User;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Asked by `convoy up` before it moves the panel to another address. Prints nothing if nobody needs
 * a recovery code afterwards.
 */
class CheckPasskeyAddressCommand extends Command
{
    protected $description = 'Say which accounts need a recovery code once the panel is at another address.';

    protected $signature = 'users:check-passkeys {host : The panel\'s new domain}';

    public function handle(): int
    {
        $host = mb_strtolower(trim((string) $this->argument('host')));

        $affected = User::query()
            ->whereNull('two_factor_confirmed_at')
            ->whereNull('suspended_at')
            ->whereHas('passkeys')
            ->whereDoesntHave('passkeys', fn (Builder $query) => $query->where('relying_party_id', $host));
        $count = (clone $affected)->count();

        if ($count === 0) {
            return self::SUCCESS;
        }

        // The one who would have to let the others back in.
        $email = $affected
            ->orderByRaw('admin_role_id is not distinct from ? desc', [User::superadminRoleId()])
            ->orderBy('id')
            ->value('email');

        $this->line($count === 1
            ? "{$email} has a passkey as the only second step and will need a recovery code."
            : "{$count} accounts have a passkey as their only second step and will need a recovery code, including {$email}.");

        return self::SUCCESS;
    }
}

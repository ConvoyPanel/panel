<?php

namespace App\Console\Commands\Api;

use App\Enums\Api\ApiKeyType;
use App\Enums\Audit\AuditEvent;
use App\Facades\Audit;
use App\Models\PersonalAccessToken;
use App\Models\SystemActor;
use Illuminate\Console\Command;

/** The other half of {@see CreateApplicationTokenCommand}, for a script that replaces its token. */
class RevokeApplicationTokenCommand extends Command
{
    protected $description = 'Revoke an application API token.';

    protected $signature = 'tokens:revoke
        {name? : The name of the token}
        {--id= : Its ID, when several tokens have the name}';

    protected $help = <<<'TEXT'
        Examples:
          php artisan tokens:revoke terraform
          php artisan tokens:revoke --id=12
        TEXT;

    public function handle(): int
    {
        $name = $this->argument('name');
        $id = $this->option('id');

        if (blank($name) === blank($id)) {
            $this->components->error('Give the name of the token, or its ID with --id.');

            return self::FAILURE;
        }

        $tokens = PersonalAccessToken::query()
            ->where('type', ApiKeyType::APPLICATION)
            ->when(blank($id), fn ($query) => $query->where('name', $name))
            ->when(filled($id), fn ($query) => $query->whereKey(ctype_digit((string) $id) ? (int) $id : 0))
            ->orderBy('id')
            ->get();

        if ($tokens->isEmpty()) {
            $this->components->error(blank($id)
                ? "There is no application token called {$name}."
                : "There is no application token with the ID {$id}.");

            return self::FAILURE;
        }

        if ($tokens->count() > 1) {
            $this->components->error("{$tokens->count()} tokens are called {$name}. Revoke one with --id.");
            $this->table(['ID', 'Created', 'Last used'], $tokens->map(fn (PersonalAccessToken $token): array => [
                $token->id,
                $token->created_at?->toDateTimeString(),
                $token->last_used_at?->toDateTimeString() ?? 'Never',
            ]));

            return self::FAILURE;
        }

        $token = $tokens->sole();
        $token->delete();

        Audit::record(
            AuditEvent::ADMIN_TOKEN_DELETED,
            subject: $token,
            properties: ['name' => $token->name, 'via' => 'cli'],
            actor: SystemActor::instance(),
        );

        $this->components->info("Revoked token {$token->name}.");

        return self::SUCCESS;
    }
}

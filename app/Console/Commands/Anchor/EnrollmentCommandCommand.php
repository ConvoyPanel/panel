<?php

namespace App\Console\Commands\Anchor;

use App\Data\Anchor\AnchorEnrollmentKeyData;
use App\Enums\Anchor\AnchorMode;
use App\Enums\Audit\AuditEvent;
use App\Facades\Audit;
use App\Models\Node;
use App\Models\Relay;
use App\Models\SystemActor;
use App\Services\Anchor\AnchorEnrollmentKeyService;
use App\Services\Anchor\AnchorEnrollmentService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Prints an enrollment command on the panel's host: `convoy enrollment-command`.
 *
 * The same commands the panel issues, so the key they pin can come over SSH
 * rather than through a browser that clicked through a certificate warning.
 */
class EnrollmentCommandCommand extends Command
{
    protected $description = 'Print the command that enrolls a node or relay with Anchor.';

    protected $signature = 'anchor:enrollment-command
        {node? : The node to enroll again, by id or name}
        {--relay= : The relay to enroll again, by id or name}
        {--new= : Print a single-use command for a new node, good for 15 minutes, listed in the panel under this label}';

    protected $help = <<<'TEXT'
        Enrolling an existing node or relay again replaces Anchor's credentials, so open consoles
        through it disconnect.

        Examples:
          convoy enrollment-command pve-07
          convoy enrollment-command --new "Rack 4"
          convoy enrollment-command --relay "Edge relay"
        TEXT;

    public function handle(AnchorEnrollmentService $enrollment, AnchorEnrollmentKeyService $keys): int
    {
        $node = $this->argument('node');
        $relay = $this->option('relay');
        $new = $this->option('new');

        if (count(array_filter([$node, $relay, $new], fn ($value) => filled($value))) !== 1) {
            $this->components->error('Name one node, one relay with --relay, or a new node with --new.');

            return self::FAILURE;
        }

        if (filled($new)) {
            return $this->newNode((string) $new, $keys);
        }

        $installation = filled($node)
            ? $this->find(Node::query(), (string) $node, ['display_name', 'name'], 'node')
            : $this->find(Relay::query(), (string) $relay, ['name'], 'relay');

        if ($installation === null) {
            return self::FAILURE;
        }

        if ($installation instanceof Relay && $installation->bundled) {
            $this->components->error("The bundled relay enrolls itself with CONVOY_RELAY_TOKEN from .env. To enroll it again, run 'convoy restart relay'.");

            return self::FAILURE;
        }

        /** @var Node|Relay $installation */
        $details = $enrollment->issue($installation);

        Audit::record(
            AuditEvent::ADMIN_ANCHOR_ENROLLMENT_ROTATED,
            subject: $installation,
            properties: ['name' => $installation->anchorName(), 'via' => 'cli'],
            actor: SystemActor::instance(),
        );

        $this->line($details->command);
        $this->newLine();
        $this->line("Run it as root on {$installation->anchorName()} within 15 minutes. It replaces Anchor's credentials there, so open consoles through it disconnect.");

        return self::SUCCESS;
    }

    private function newNode(string $name, AnchorEnrollmentKeyService $keys): int
    {
        if (mb_strlen($name) > 191) {
            $this->components->error('The name must be at most 191 characters.');

            return self::FAILURE;
        }

        $issued = $keys->issue(name: $name, mode: AnchorMode::AGENT, maxUses: 1, expiresInMinutes: 15);

        Audit::record(
            AuditEvent::ADMIN_ANCHOR_ENROLLMENT_KEY_CREATED,
            subject: $issued->key,
            properties: [
                'name' => $issued->key->name,
                'mode' => AnchorMode::AGENT->value,
                'max_uses' => 1,
                'expires_at' => $issued->key->expires_at?->toIso8601String(),
                'tags' => [],
                'via' => 'cli',
            ],
            actor: SystemActor::instance(),
        );

        $this->line((string) AnchorEnrollmentKeyData::fromModel($issued->key, $issued->token)->command);
        $this->newLine();
        $this->line('Run it as root on the Proxmox host within 15 minutes. It enrolls one node.');

        return self::SUCCESS;
    }

    /**
     * The record with this id, or the one with this name.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  list<string>  $columns
     * @return TModel|null
     */
    private function find(Builder $query, string $value, array $columns, string $what): ?Model
    {
        if (ctype_digit($value) && ($found = (clone $query)->find((int) $value)) !== null) {
            return $found;
        }

        $matches = (clone $query)
            ->where(fn (Builder $where) => collect($columns)->each(fn (string $column) => $where->orWhere($column, $value)))
            ->limit(2)
            ->get();

        if ($matches->count() === 1) {
            return $matches->first();
        }

        $this->components->error($matches->isEmpty()
            ? "There's no {$what} named {$value}."
            : "More than one {$what} is named {$value}. Name it by its id instead.");

        return null;
    }
}

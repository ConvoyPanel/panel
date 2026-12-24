<?php

namespace App\Services\Maintenance;

use App\Models\Node;
use App\Models\Relay;
use App\Models\User;
use App\Models\Webhook;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Whether this release and this APP_KEY belong to the database.
 *
 * With another APP_KEY the panel starts and looks fine, and every node, authenticator and mail
 * password in it has become unreadable, one error at a time. So the database keeps a value
 * encrypted with its key, which is checked before the panel starts.
 */
class DatabaseCheck
{
    private const GROUP = 'install';

    private const NAME = 'app_key_check';

    public function __construct(private Encrypter $encrypter, private Migrator $migrator) {}

    /** Migrations a newer release ran on this database, by name. */
    public function newerMigrations(): Collection
    {
        if (! Schema::hasTable('migrations')) {
            return collect();
        }

        // The settings' migrations live in a directory of their own, and register themselves.
        $known = collect($this->migrator->getMigrationFiles([
            database_path('migrations'),
            database_path('settings'),
            ...$this->migrator->paths(),
        ]))->keys();

        // By date: an older release's own migrations, like some of 5.x's, are gone from this one.
        return DB::table('migrations')->pluck('migration')
            ->diff($known)
            ->filter(fn (string $name) => $name > $known->max())
            ->values();
    }

    /** False when what the database holds was encrypted with another APP_KEY. */
    public function keyBelongs(): bool
    {
        if (! Schema::hasTable('settings')) {
            return true;
        }

        $marker = $this->marker();

        if ($marker !== null) {
            return $this->decrypts($marker);
        }

        // From before the marker. One readable secret is enough: a node enrolled again after the
        // key changed would be readable, and the panel has been running with this key since.
        $secrets = $this->secrets();

        return $secrets->isEmpty() || $secrets->contains(fn (string $secret) => $this->decrypts($secret));
    }

    /** Notes the current APP_KEY in a database that has none. */
    public function remember(): void
    {
        if (! Schema::hasTable('settings')) {
            return;
        }

        DB::table('settings')->insertOrIgnore([
            'group' => self::GROUP,
            'name' => self::NAME,
            'locked' => false,
            'payload' => json_encode($this->encrypter->encrypt('convoy', serialize: false)),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function marker(): ?string
    {
        $payload = DB::table('settings')
            ->where('group', self::GROUP)
            ->where('name', self::NAME)
            ->value('payload');

        return $payload === null ? null : (string) json_decode($payload);
    }

    /** @return Collection<int, string> */
    private function secrets(): Collection
    {
        return collect([
            [Node::class, 'agent_secret'],
            [Relay::class, 'secret'],
            [Webhook::class, 'secret'],
            [User::class, 'two_factor_secret'],
        ])
            // A restored backup is checked before its migrations run, so a column can be missing.
            ->filter(fn (array $source) => Schema::hasColumn((new $source[0])->getTable(), $source[1]))
            ->flatMap(fn (array $source) => DB::table((new $source[0])->getTable())
                ->whereNotNull($source[1])
                ->latest('id')
                ->limit(10)
                ->pluck($source[1]))
            ->values();
    }

    private function decrypts(string $value): bool
    {
        try {
            $this->encrypter->decrypt($value, unserialize: false);

            return true;
        } catch (DecryptException) {
            return false;
        }
    }
}

<?php

namespace Database\Seeders;

use App\Enums\Audit\AuditEvent;
use App\Enums\User\UserType;
use App\Models\AdminRole;
use App\Models\AuditLog;
use App\Models\ImageDefinition;
use App\Models\ImageGroup;
use App\Models\ImageUpload;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Server;
use App\Models\Storage;
use App\Models\User;
use App\Settings\PermissionSettings;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;

/**
 * Puts the database into the state the Playwright suite (`tests/e2e`) starts from.
 *
 * Run by the suite's global setup before every run, so it resets rather than
 * adds: the accounts get their password, type and role back, guest
 * accounts are switched off, whatever a previous run imported or uploaded is
 * deleted, and the limits server's limits are switched off again and its usage reset to a value that isn't a whole MiB. The account details are mirrored in `tests/e2e/support/users.ts`.
 *
 *   ddev artisan db:seed --class=E2eSeeder
 */
class E2eSeeder extends Seeder
{
    public const PASSWORD = 'password';

    public const SUPERADMIN_EMAIL = 'admin@e2e.test';

    public const USER_EMAIL = 'user@e2e.test';

    public const GUEST_EMAIL = 'guest@e2e.test';

    /** An account for each limited role the panel comes with. */
    public const STAFF = [
        'support@e2e.test' => 'Support',
        'billing@e2e.test' => 'Billing',
        'network@e2e.test' => 'Network',
    ];

    /** Roles a run creates are named with this prefix, so the next run can find them. */
    public const ROLE_PREFIX = 'E2E ';

    public const UPLOAD_GROUP = 'E2E Uploads';

    public const UPLOAD_IMAGE = 'E2E Upload Target';

    /** Owned by the plain user. Its node isn't a real Proxmox host. */
    public const LIMITS_SERVER = 'E2E Limits';

    /** A node a server can be placed on, with one storage and one bridge. Nothing answers there. */
    public const BUILD_NODE = 'E2E Node';

    /**
     * Passkey renames the superadmin made, old name to new, for the audit feed spec: one from an
     * Arabic name, and one from a name with an unclosed right-to-left override in it, which the
     * panel no longer accepts but an older row can still hold.
     */
    public const BIDI_RENAMES = [
        'مفتاحي' => 'E2E work key',
        "E2E \u{202E}yek" => 'E2E key 2',
    ];

    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command->error('E2eSeeder resets accounts and images. Refusing to run in production.');

            return;
        }

        $this->seedAccounts();
        $this->resetSettings();
        $this->resetRoles();
        $this->resetImages();
        $this->resetLimitsServer();
        $this->seedBuildNode();
        $this->resetBidiRenames();

        $this->command->info('Seeded the e2e accounts and fixtures.');
    }

    private function seedAccounts(): void
    {
        $this->account(self::SUPERADMIN_EMAIL, 'E2E Superadmin', [
            'type' => UserType::STANDARD,
            'admin_role_id' => AdminRole::superadmin()->id,
        ]);

        $this->account(self::USER_EMAIL, 'E2E User', [
            'type' => UserType::STANDARD,
            'admin_role_id' => null,
        ]);

        $this->account(self::GUEST_EMAIL, 'E2E Guest', [
            'type' => UserType::GUEST,
            'admin_role_id' => null,
        ]);

        foreach (self::STAFF as $email => $role) {
            $this->account($email, "E2E {$role}", [
                'type' => UserType::STANDARD,
                'admin_role_id' => AdminRole::query()->where('name', $role)->value('id'),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function account(string $email, string $name, array $attributes): void
    {
        $user = User::query()->firstOrNew(['email' => $email]);

        $user->forceFill([
            'name' => $name,
            'password' => Hash::make(self::PASSWORD),
            'email_verified_at' => $user->email_verified_at ?? now(),
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            ...$attributes,
        ])->save();
    }

    private function resetSettings(): void
    {
        $settings = app(PermissionSettings::class);
        $settings->allow_guest_accounts = false;
        $settings->save();
    }

    private function resetRoles(): void
    {
        // users.admin_role_id is nullOnDelete, so anyone left on one of these drops back to no role.
        AdminRole::query()
            ->where('is_system', false)
            ->where('name', 'like', self::ROLE_PREFIX.'%')
            ->delete();
    }

    private function resetLimitsServer(): void
    {
        $server = Server::query()->where('name', self::LIMITS_SERVER)->first()
            ?? Server::factory()
                ->for(User::query()->where('email', self::USER_EMAIL)->firstOrFail())
                ->create(['name' => self::LIMITS_SERVER]);

        $server->update([
            'backup_count_limit' => -1,
            'backup_size_limit' => -1,
            'bandwidth_limit' => -1,
            // Counted in bytes by the usage sync, so rarely a whole MiB.
            'bandwidth_usage' => 387_254_820,
        ]);
    }

    private function seedBuildNode(): void
    {
        if (Node::query()->where('display_name', self::BUILD_NODE)->exists()) {
            return;
        }

        $node = Node::factory()->create(['display_name' => self::BUILD_NODE, 'name' => 'e2e']);
        $node->storages()->attach(Storage::factory()->create(['display_name' => 'E2E Storage']));
        NetworkInterface::factory()->create(['node_id' => $node->id, 'name' => 'vmbr0']);
    }

    private function resetImages(): void
    {
        $catalog = json_decode(
            (string) file_get_contents(base_path('tests/e2e/fixtures/registry.json')),
            true,
        );

        $groups = collect($catalog['groups'] ?? []);

        // Definitions and versions cascade with their group. An import adopts a group
        // by name as well as by slug, so both are cleared.
        ImageGroup::query()
            ->whereIn('registry_slug', $groups->pluck('id'))
            ->orWhereIn('name', $groups->pluck('display_name')->push(self::UPLOAD_GROUP))
            ->get()
            ->each->delete();

        ImageUpload::query()
            ->whereIn('user_id', User::query()->where('email', self::SUPERADMIN_EMAIL)->select('id'))
            ->get()
            ->each->delete();

        $group = ImageGroup::query()->create([
            'name' => self::UPLOAD_GROUP,
            'is_admin_only' => false,
        ]);

        ImageDefinition::query()->create([
            'image_group_id' => $group->id,
            'name' => self::UPLOAD_IMAGE,
            'ostype' => 'l26',
            'hardware' => [],
            'is_admin_only' => false,
        ]);

        // The catalog is cached by URL; drop it so an edited fixture is read fresh.
        Cache::forget('images.registry.'.sha1((string) config('convoy.registry.url')));
    }

    private function resetBidiRenames(): void
    {
        $admin = User::query()->where('email', self::SUPERADMIN_EMAIL)->firstOrFail();

        AuditLog::query()
            ->where('event', AuditEvent::ACCOUNT_PASSKEY_RENAMED)
            ->where('actor_type', $admin->getMorphClass())
            ->where('actor_id', $admin->id)
            ->delete();

        // Written directly rather than through Audit::record(), so no webhook hears about them.
        foreach (self::BIDI_RENAMES as $from => $to) {
            $entry = new AuditLog([
                'event' => AuditEvent::ACCOUNT_PASSKEY_RENAMED,
                'properties' => ['from' => $from, 'to' => $to],
                'actor_label' => $admin->name,
            ]);
            $entry->actor()->associate($admin);
            $entry->subject()->associate($admin);
            $entry->save();
        }
    }
}

<?php

namespace App\Enums\Audit;

/**
 * The audit event catalog. Every audited action in the panel has exactly one case here.
 *
 * Values are `<area>.<thing>.<verb>` and are a **stable API** — they are written to the database,
 * returned by the client and admin audit endpoints, and matched exhaustively by the frontend copy
 * map. Renaming a value orphans every historical row that carries it, so treat these as immutable
 * once shipped; the human-readable wording lives on the frontend precisely so it can change freely
 * without touching stored data.
 *
 * This enum is transformed into a TypeScript string union in `resources/scripts/types/generated.d.ts`,
 * which is what makes the frontend's `Record<AuditEvent, ...>` copy map fail to compile when a case
 * is added here without matching wording.
 *
 * Adding an event: add the case, and only touch {@see self::retention()} or {@see self::visibility()}
 * if it needs something other than the default (pruned on the standard window, visible to clients).
 */
enum AuditEvent: string
{
    // -----------------------------------------------------------------------------------------
    // Authentication. Subject is the User being authenticated (null on a failed login where no
    // account matched). These are the events an operator reaches for after a compromise.
    // -----------------------------------------------------------------------------------------
    // Recorded from Laravel's own auth events rather than call sites, because the controllers
    // behind them belong to Fortify. Deliberately only three: a passkey login, a completed
    // two-factor challenge and an identity re-confirmation all end in Auth::login(), so giving
    // them their own cases would double-count a single sign-in.
    case AUTH_LOGIN_SUCCEEDED = 'auth.login.succeeded';
    case AUTH_LOGIN_FAILED = 'auth.login.failed';
    case AUTH_LOGOUT = 'auth.logout';
    case AUTH_INVITE_ACCEPTED = 'auth.invite.accepted';
    case AUTH_PASSWORD_RESET_REQUESTED = 'auth.password-reset.requested';
    case AUTH_PASSWORD_RESET_COMPLETED = 'auth.password-reset.completed';

    // -----------------------------------------------------------------------------------------
    // Account and credential management. Subject is the User.
    // -----------------------------------------------------------------------------------------
    case ACCOUNT_PROFILE_UPDATED = 'account.profile.updated';
    // The new address is in `email`. It counts once the link sent to it is opened.
    case ACCOUNT_EMAIL_CHANGE_REQUESTED = 'account.email.change-requested';
    case ACCOUNT_AVATAR_UPDATED = 'account.avatar.updated';
    case ACCOUNT_PASSWORD_UPDATED = 'account.password.updated';
    case ACCOUNT_TWO_FACTOR_ENABLED = 'account.two-factor.enabled';
    case ACCOUNT_TWO_FACTOR_CONFIRMED = 'account.two-factor.confirmed';
    case ACCOUNT_TWO_FACTOR_DISABLED = 'account.two-factor.disabled';
    case ACCOUNT_RECOVERY_CODES_REGENERATED = 'account.recovery-codes.regenerated';
    case ACCOUNT_PASSKEY_CREATED = 'account.passkey.created';
    case ACCOUNT_PASSKEY_RENAMED = 'account.passkey.renamed';
    case ACCOUNT_PASSKEY_DELETED = 'account.passkey.deleted';
    case ACCOUNT_SSH_KEY_CREATED = 'account.ssh-key.created';
    case ACCOUNT_SSH_KEY_DELETED = 'account.ssh-key.deleted';
    case ACCOUNT_API_KEY_CREATED = 'account.api-key.created';
    case ACCOUNT_API_KEY_DELETED = 'account.api-key.deleted';
    case ACCOUNT_SESSION_REVOKED = 'account.session.revoked';
    case ACCOUNT_OTHER_SESSIONS_REVOKED = 'account.other-sessions.revoked';
    case ACCOUNT_SESSIONS_REVOKED = 'account.sessions.revoked';
    case ACCOUNT_OAUTH_CONNECTION_CREATED = 'account.oauth-connection.created';
    case ACCOUNT_OAUTH_CONNECTION_DELETED = 'account.oauth-connection.deleted';

    // -----------------------------------------------------------------------------------------
    // Client-side server actions. Subject is the Server. These are the bulk of #53.
    // -----------------------------------------------------------------------------------------
    // One event carrying the PowerCommand as a property, rather than a case per signal. There are
    // seven signals and an admin mirror of each; enumerating them would mean fourteen cases and a
    // catalog change every time PowerCommand grows. The frontend renders this one key through an
    // exhaustive map over PowerCommand, which is itself a generated TS union.
    case SERVER_POWER_SENT = 'server.power.sent';
    // Recorded by the node's poll: the server ran before its node restarted, and Proxmox didn't
    // start it again. Properties carry the cause, a MissedStartCause. Actor is the SystemActor.
    case SERVER_START_MISSED = 'server.power.start-missed';
    case SERVER_REINSTALLED = 'server.reinstalled';
    case SERVER_REINSTALL_CANCELED = 'server.reinstall-canceled';
    case SERVER_INSTALLATION_RETRIED = 'server.installation.retried';
    case SERVER_RENAMED = 'server.renamed';
    case SERVER_CONSOLE_SESSION_CREATED = 'server.console.session-created';
    case SERVER_CONSOLE_DISPLAY_ENABLED = 'server.console.display-enabled';
    case SERVER_CONSOLE_SERIAL_ENABLED = 'server.console.serial-enabled';
    case SERVER_BACKUP_CREATED = 'server.backup.created';
    case SERVER_BACKUP_DELETED = 'server.backup.deleted';
    case SERVER_BACKUP_LOCKED = 'server.backup.locked';
    case SERVER_BACKUP_UNLOCKED = 'server.backup.unlocked';
    // Recorded when the restore is asked for, so it says the restore started; the restore can
    // still fail. A failure is its own entry, by the system, from the job that watches the task.
    case SERVER_BACKUP_RESTORED = 'server.backup.restored';
    case SERVER_BACKUP_RESTORE_FAILED = 'server.backup.restore-failed';
    case SERVER_BACKUP_SCHEDULE_CREATED = 'server.backup-schedule.created';
    case SERVER_BACKUP_SCHEDULE_UPDATED = 'server.backup-schedule.updated';
    case SERVER_BACKUP_SCHEDULE_DELETED = 'server.backup-schedule.deleted';
    // A client changing an admin backup policy on their own server: its timing
    // and keep count, or whether it runs. Reset puts the timing back.
    case SERVER_BACKUP_POLICY_UPDATED = 'server.backup-policy.updated';
    case SERVER_BACKUP_POLICY_RESET = 'server.backup-policy.reset';
    case SERVER_FIREWALL_OPTIONS_UPDATED = 'server.firewall.options-updated';
    case SERVER_FIREWALL_RULE_CREATED = 'server.firewall.rule-created';
    case SERVER_FIREWALL_RULE_UPDATED = 'server.firewall.rule-updated';
    case SERVER_FIREWALL_RULE_DELETED = 'server.firewall.rule-deleted';
    case SERVER_FIREWALL_RULE_MOVED = 'server.firewall.rule-moved';
    // A client turning an admin firewall policy off or back on for their own server.
    case SERVER_FIREWALL_POLICY_UPDATED = 'server.firewall.policy-updated';
    case SERVER_PORT_FORWARD_CREATED = 'server.port-forward.created';
    case SERVER_PORT_FORWARD_UPDATED = 'server.port-forward.updated';
    case SERVER_PORT_FORWARD_DELETED = 'server.port-forward.deleted';
    case SERVER_AUTH_SETTINGS_UPDATED = 'server.settings.auth-updated';
    case SERVER_BOOT_ORDER_UPDATED = 'server.settings.boot-order-updated';
    case SERVER_NETWORK_SETTINGS_UPDATED = 'server.settings.network-updated';
    case SERVER_MEDIA_MOUNTED = 'server.media.mounted';
    case SERVER_MEDIA_UNMOUNTED = 'server.media.unmounted';
    // A move gave the server other addresses or forwarded ports. Properties carry both lists, each
    // entry with what it was (`from`) and what it is now (`to`).
    case SERVER_ADDRESSES_CHANGED = 'server.addresses.changed';

    // What happens to a server without anybody asking for it. No actor. Properties carry the usage,
    // the limit, what happens at the limit and when the count starts over.
    case SERVER_BANDWIDTH_NEAR_LIMIT = 'server.bandwidth.near-limit';
    case SERVER_BANDWIDTH_LIMIT_REACHED = 'server.bandwidth.limit-reached';

    // Something was changed that only counts after a restart. `changes` lists all that waits for it.
    case SERVER_RESTART_PENDING = 'server.restart.pending';

    // Sharing a server. Subject is the Server, so the owner sees these in its activity feed --
    // which is the point: a grant handed out months ago should not be invisible.
    case SERVER_SUBUSER_ADDED = 'server.subuser.added';
    case SERVER_SUBUSER_UPDATED = 'server.subuser.updated';
    case SERVER_SUBUSER_REMOVED = 'server.subuser.removed';

    // -----------------------------------------------------------------------------------------
    // Administrative actions on a server. Subject is the Server, so these surface in the owning
    // client's activity feed too — deliberately, since they are things done *to* their server.
    // -----------------------------------------------------------------------------------------
    case ADMIN_SERVER_CREATED = 'admin.server.created';
    case ADMIN_SERVER_UPDATED = 'admin.server.updated';
    // An operator gave the server to another account. Properties carry both accounts' emails and
    // how many sub-users lost access.
    case ADMIN_SERVER_OWNER_CHANGED = 'admin.server.owner-changed';
    // Properties carry the tags added and removed.
    case ADMIN_SERVER_TAGS_UPDATED = 'admin.server.tags-updated';
    case ADMIN_SERVER_DELETED = 'admin.server.deleted';
    case ADMIN_SERVER_POWER_SENT = 'admin.server.power-sent';
    case ADMIN_SERVER_BUILD_UPDATED = 'admin.server.build-updated';
    case ADMIN_SERVER_SUSPENDED = 'admin.server.suspended';
    case ADMIN_SERVER_UNSUSPENDED = 'admin.server.unsuspended';
    case ADMIN_SERVER_DISK_CREATED = 'admin.server.disk-created';
    case ADMIN_SERVER_DISK_UPDATED = 'admin.server.disk-updated';
    // An operator moved a disk to another storage on the server's node. Properties carry the disk
    // and both storages' names.
    case ADMIN_SERVER_DISK_MOVED = 'admin.server.disk-moved';
    // An operator changed the guest's CPU type, start on boot or guest agent. Properties carry
    // which of them changed, and to what.
    case ADMIN_SERVER_HARDWARE_UPDATED = 'admin.server.hardware-updated';
    case ADMIN_SERVER_DISK_DELETED = 'admin.server.disk-deleted';
    // An administrator retrying the settings that failed to apply after a restore.
    case ADMIN_SERVER_RESTORE_SETTINGS_APPLIED = 'admin.server.restore-settings-applied';

    /** An admin said the VM Convoy didn't recognize is the server's. */
    case ADMIN_SERVER_GUEST_CONFIRMED = 'admin.server.guest-confirmed';
    // An operator changed which addresses the server holds after it was created. Properties carry
    // the addresses, by IP.
    case ADMIN_SERVER_ADDRESSES_ADDED = 'admin.server.addresses-added';
    case ADMIN_SERVER_ADDRESS_REMOVED = 'admin.server.address-removed';
    case ADMIN_SERVER_PRIMARY_ADDRESS_CHANGED = 'admin.server.primary-address-changed';
    // Recorded by the placement reconciler when PVE moved the guest (HA
    // recovery, migration) and Convoy followed. Actor is the SystemActor.
    case ADMIN_SERVER_REHOMED = 'admin.server.rehomed';
    // An operator moved the guest to another member of its cluster. Properties
    // carry the source, the destination and what happened to the addresses.
    case ADMIN_SERVER_MIGRATED = 'admin.server.migrated';
    // It waits for its turn among servers that move one after another. The one
    // above is recorded when it starts to move.
    case ADMIN_SERVER_MIGRATION_QUEUED = 'admin.server.migration-queued';
    case ADMIN_SERVER_MIGRATION_CANCELED = 'admin.server.migration-canceled';
    // The steps a failed one had left were tried again.
    case ADMIN_SERVER_MIGRATION_RESUMED = 'admin.server.migration-resumed';
    // An existing guest on a registered node was imported through the wizard.
    // Properties carry the node, the vmid, how many addresses were claimed, and
    // the addresses and NICs removed from the guest.
    case ADMIN_SERVER_IMPORTED = 'admin.server.imported';
    case ADMIN_BACKUP_DELETED = 'admin.backup.deleted';

    // -----------------------------------------------------------------------------------------
    // Infrastructure. Subject is the Node or the nested resource. Never client-visible.
    // -----------------------------------------------------------------------------------------
    case ADMIN_NODE_CREATED = 'admin.node.created';
    case ADMIN_NODE_UPDATED = 'admin.node.updated';
    case ADMIN_NODE_DELETED = 'admin.node.deleted';
    // The panel found the node gone, or back. Neither has an actor.
    case ADMIN_NODE_UNREACHABLE = 'admin.node.unreachable';
    case ADMIN_NODE_RECOVERED = 'admin.node.recovered';
    case ADMIN_ISO_CREATED = 'admin.iso.created';
    case ADMIN_ISO_UPDATED = 'admin.iso.updated';
    case ADMIN_ISO_DELETED = 'admin.iso.deleted';
    case ADMIN_ISO_UPLOADED = 'admin.iso.uploaded';
    case ADMIN_NODE_INTERFACE_CREATED = 'admin.node.interface-created';
    case ADMIN_NODE_INTERFACE_UPDATED = 'admin.node.interface-updated';
    case ADMIN_NODE_INTERFACE_DELETED = 'admin.node.interface-deleted';
    case ADMIN_NODE_ACCESS_BLOCKED = 'admin.node.access-blocked';
    case ADMIN_NODE_ACCESS_ALLOWED = 'admin.node.access-allowed';
    case ADMIN_NODE_VLAN_CREATED = 'admin.node.vlan-created';
    case ADMIN_NODE_VLAN_UPDATED = 'admin.node.vlan-updated';
    case ADMIN_NODE_VLAN_DELETED = 'admin.node.vlan-deleted';
    case ADMIN_NODE_STORAGE_CREATED = 'admin.node.storage-created';
    case ADMIN_NODE_STORAGE_UPDATED = 'admin.node.storage-updated';
    case ADMIN_NODE_STORAGE_DELETED = 'admin.node.storage-deleted';
    case ADMIN_NODE_STORAGE_BACKUP_ORDER_UPDATED = 'admin.node.storage-backup-order-updated';
    // The first two have no actor: the node's agent reported a new cluster CA.
    // Updated means the panel verified it, held that it couldn't.
    case ADMIN_NODE_CLUSTER_CA_UPDATED = 'admin.node.cluster-ca-updated';
    case ADMIN_NODE_CLUSTER_CA_HELD = 'admin.node.cluster-ca-held';
    case ADMIN_NODE_CLUSTER_CA_APPROVED = 'admin.node.cluster-ca-approved';
    // The operator cleared the cluster identity tripwire (see ClusterIdentityService).
    /** An admin ended the pause after a restore of the panel. */
    case ADMIN_NODE_CHANGES_RESUMED = 'admin.node-changes.resumed';
    case ADMIN_CLUSTER_UNFLAGGED = 'admin.cluster.unflagged';
    // The operator approved turning on Proxmox's datacenter firewall (see ClusterFirewallService).
    case ADMIN_CLUSTER_FIREWALL_APPROVED = 'admin.cluster.firewall-approved';
    // Retired: locations were replaced by node tags. See self::isRetired().
    case ADMIN_LOCATION_CREATED = 'admin.location.created';
    case ADMIN_LOCATION_UPDATED = 'admin.location.updated';
    case ADMIN_LOCATION_DELETED = 'admin.location.deleted';
    case ADMIN_RELAY_CREATED = 'admin.relay.created';
    case ADMIN_RELAY_UPDATED = 'admin.relay.updated';
    case ADMIN_RELAY_DELETED = 'admin.relay.deleted';
    case ADMIN_ANCHOR_ENROLLMENT_ROTATED = 'admin.anchor.enrollment-rotated';
    case ADMIN_ANCHOR_ENROLLMENT_KEY_CREATED = 'admin.anchor.enrollment-key-created';
    case ADMIN_ANCHOR_ENROLLMENT_KEY_REVOKED = 'admin.anchor.enrollment-key-revoked';
    case ADMIN_ANCHOR_ENROLLMENT_KEY_DELETED = 'admin.anchor.enrollment-key-deleted';
    case ADMIN_ANCHOR_ENROLLMENT_KEY_UPDATED = 'admin.anchor.enrollment-key-updated';
    // Retired: hosts no longer wait for approval. See self::isRetired().
    case ADMIN_ANCHOR_APPROVED = 'admin.anchor.approved';
    case ADMIN_ANCHOR_REJECTED = 'admin.anchor.rejected';

    /*
     * Nobody at a keyboard did this -- a machine presented a key and the panel
     * acted on it. That is carried by the row having no actor, not by the area:
     * the prefixes are a closed, frontend-matched set, and keeping this one
     * under `admin.anchor` means filtering by that area returns the whole story
     * of an installation, self-enrollment included.
     */
    case ADMIN_ANCHOR_SELF_ENROLLED = 'admin.anchor.self-enrolled';
    // The panel's identity key (`convoy panel-key`): a rotation started, finished, or the key
    // replaced outright.
    case ADMIN_ANCHOR_PANEL_KEY_ROTATED = 'admin.anchor.panel-key-rotated';
    case ADMIN_ANCHOR_PANEL_KEY_RETIRED = 'admin.anchor.panel-key-retired';
    case ADMIN_ANCHOR_PANEL_KEY_REPLACED = 'admin.anchor.panel-key-replaced';

    // -----------------------------------------------------------------------------------------
    // IP address management. Subject is the block group, block, or address.
    // -----------------------------------------------------------------------------------------
    case ADMIN_ADDRESS_BLOCK_GROUP_CREATED = 'admin.address-block-group.created';
    case ADMIN_ADDRESS_BLOCK_GROUP_UPDATED = 'admin.address-block-group.updated';
    case ADMIN_ADDRESS_BLOCK_GROUP_DELETED = 'admin.address-block-group.deleted';
    case ADMIN_ADDRESS_BLOCK_GROUP_NODE_ATTACHED = 'admin.address-block-group.node-attached';
    case ADMIN_ADDRESS_BLOCK_GROUP_NODE_DETACHED = 'admin.address-block-group.node-detached';
    case ADMIN_ADDRESS_BLOCK_CREATED = 'admin.address-block.created';
    case ADMIN_ADDRESS_BLOCK_UPDATED = 'admin.address-block.updated';
    case ADMIN_ADDRESS_BLOCK_DELETED = 'admin.address-block.deleted';
    case ADMIN_ADDRESS_BLOCK_MOVED = 'admin.address-block.moved';
    case ADMIN_ADDRESS_GENERATED = 'admin.address.generated';
    case ADMIN_ADDRESS_UPDATED = 'admin.address.updated';
    case ADMIN_ADDRESS_DELETED = 'admin.address.deleted';
    case ADMIN_ADDRESS_RESERVED = 'admin.address.reserved';
    case ADMIN_ADDRESS_UNRESERVED = 'admin.address.unreserved';

    // -----------------------------------------------------------------------------------------
    // Users, tokens and panel configuration. Subject is the User, token, or null for settings.
    // -----------------------------------------------------------------------------------------
    case ADMIN_USER_CREATED = 'admin.user.created';
    case ADMIN_USER_UPDATED = 'admin.user.updated';
    case ADMIN_USER_DELETED = 'admin.user.deleted';
    case ADMIN_USER_SSO_TOKEN_GENERATED = 'admin.user.sso-token-generated';
    case ADMIN_USER_INVITED = 'admin.user.invited';
    case ADMIN_USER_INVITE_REVOKED = 'admin.user.invite-revoked';
    case ADMIN_USER_TYPE_CHANGED = 'admin.user.type-changed';
    case ADMIN_USER_ROLE_CHANGED = 'admin.user.role-changed';
    case ADMIN_USER_SUSPENDED = 'admin.user.suspended';
    case ADMIN_USER_UNSUSPENDED = 'admin.user.unsuspended';
    case ADMIN_ROLE_CREATED = 'admin.role.created';
    case ADMIN_ROLE_UPDATED = 'admin.role.updated';
    case ADMIN_ROLE_DELETED = 'admin.role.deleted';
    case ADMIN_TOKEN_CREATED = 'admin.token.created';
    case ADMIN_TOKEN_UPDATED = 'admin.token.updated';
    case ADMIN_TOKEN_DELETED = 'admin.token.deleted';
    case ADMIN_WEBHOOK_CREATED = 'admin.webhook.created';
    case ADMIN_WEBHOOK_UPDATED = 'admin.webhook.updated';
    case ADMIN_WEBHOOK_DELETED = 'admin.webhook.deleted';
    case ADMIN_WEBHOOK_TESTED = 'admin.webhook.tested';
    case ADMIN_SETTINGS_ACCOUNT_UPDATED = 'admin.settings.account-updated';
    case ADMIN_SETTINGS_ANCHOR_UPDATED = 'admin.settings.anchor-updated';
    case ADMIN_SETTINGS_BANDWIDTH_UPDATED = 'admin.settings.bandwidth-updated';
    case ADMIN_SETTINGS_MAIL_UPDATED = 'admin.settings.mail-updated';
    case ADMIN_SETTINGS_MAIL_TESTED = 'admin.settings.mail-tested';
    case ADMIN_SETTINGS_NAMESERVERS_UPDATED = 'admin.settings.nameservers-updated';
    case ADMIN_SETTINGS_OAUTH_UPDATED = 'admin.settings.oauth-updated';
    case ADMIN_SETTINGS_PERMISSIONS_UPDATED = 'admin.settings.permissions-updated';
    case ADMIN_SETTINGS_TELEMETRY_UPDATED = 'admin.settings.telemetry-updated';

    // -----------------------------------------------------------------------------------------
    // Presets, templates and provisioners. Subject is the preset, group, template or provisioner.
    // -----------------------------------------------------------------------------------------
    case ADMIN_SERVER_PRESET_CREATED = 'admin.server-preset.created';
    case ADMIN_SERVER_PRESET_UPDATED = 'admin.server-preset.updated';
    case ADMIN_SERVER_PRESET_DELETED = 'admin.server-preset.deleted';
    case ADMIN_BACKUP_POLICY_CREATED = 'admin.backup-policy.created';
    case ADMIN_BACKUP_POLICY_UPDATED = 'admin.backup-policy.updated';
    case ADMIN_BACKUP_POLICY_DELETED = 'admin.backup-policy.deleted';
    case ADMIN_FIREWALL_POLICY_CREATED = 'admin.firewall-policy.created';
    case ADMIN_FIREWALL_POLICY_UPDATED = 'admin.firewall-policy.updated';
    case ADMIN_FIREWALL_POLICY_DELETED = 'admin.firewall-policy.deleted';
    case ADMIN_IMAGE_GROUP_CREATED = 'admin.image-group.created';
    case ADMIN_IMAGE_GROUP_UPDATED = 'admin.image-group.updated';
    case ADMIN_IMAGE_GROUP_DELETED = 'admin.image-group.deleted';
    case ADMIN_IMAGE_CREATED = 'admin.image.created';
    case ADMIN_IMAGE_UPDATED = 'admin.image.updated';
    case ADMIN_IMAGE_DELETED = 'admin.image.deleted';
    case ADMIN_IMAGE_VERSION_CREATED = 'admin.image-version.created';
    case ADMIN_IMAGE_VERSION_UPDATED = 'admin.image-version.updated';
    case ADMIN_IMAGE_VERSION_DELETED = 'admin.image-version.deleted';
    case ADMIN_IMAGE_UPLOADED = 'admin.image.uploaded';
    case ADMIN_IMAGE_IMPORTED = 'admin.image.imported';
    case ADMIN_PROVISIONER_CREATED = 'admin.provisioner.created';
    case ADMIN_PROVISIONER_UPDATED = 'admin.provisioner.updated';
    case ADMIN_PROVISIONER_DELETED = 'admin.provisioner.deleted';

    /**
     * How long entries for this event survive. Defaults to the configured prune window; the listed
     * exceptions are kept forever because they are what a compromise investigation needs and they
     * are far too low-volume to be worth reclaiming.
     */
    public function retention(): AuditRetention
    {
        return match ($this) {
            self::AUTH_LOGIN_SUCCEEDED,
            self::AUTH_LOGIN_FAILED,
            self::AUTH_LOGOUT,
            self::AUTH_PASSWORD_RESET_REQUESTED,
            self::AUTH_PASSWORD_RESET_COMPLETED,
            self::ACCOUNT_PROFILE_UPDATED,
            self::ACCOUNT_EMAIL_CHANGE_REQUESTED,
            self::ACCOUNT_PASSWORD_UPDATED,
            self::ACCOUNT_TWO_FACTOR_ENABLED,
            self::ACCOUNT_TWO_FACTOR_CONFIRMED,
            self::ACCOUNT_TWO_FACTOR_DISABLED,
            self::ACCOUNT_RECOVERY_CODES_REGENERATED,
            self::ACCOUNT_PASSKEY_CREATED,
            self::ACCOUNT_PASSKEY_RENAMED,
            self::ACCOUNT_PASSKEY_DELETED,
            self::ACCOUNT_SSH_KEY_CREATED,
            self::ACCOUNT_SSH_KEY_DELETED,
            self::ACCOUNT_API_KEY_CREATED,
            self::ACCOUNT_API_KEY_DELETED,
            self::ACCOUNT_SESSION_REVOKED,
            self::ACCOUNT_OTHER_SESSIONS_REVOKED,
            self::ACCOUNT_SESSIONS_REVOKED,
            self::ACCOUNT_OAUTH_CONNECTION_CREATED,
            self::ACCOUNT_OAUTH_CONNECTION_DELETED,
            self::ADMIN_USER_CREATED,
            self::ADMIN_USER_UPDATED,
            self::ADMIN_USER_DELETED,
            self::ADMIN_USER_SSO_TOKEN_GENERATED,
            self::ADMIN_USER_TYPE_CHANGED,
            self::ADMIN_USER_ROLE_CHANGED,
            self::ADMIN_USER_SUSPENDED,
            self::ADMIN_USER_UNSUSPENDED,
            self::ADMIN_ROLE_CREATED,
            self::ADMIN_ROLE_UPDATED,
            self::ADMIN_ROLE_DELETED,
            self::ADMIN_TOKEN_CREATED,
            self::ADMIN_TOKEN_UPDATED,
            self::ADMIN_TOKEN_DELETED,
            // Where the panel sends its audit trail is as much a security fact as who holds a
            // token.
            self::ADMIN_WEBHOOK_CREATED,
            self::ADMIN_WEBHOOK_UPDATED,
            self::ADMIN_WEBHOOK_DELETED,
            self::ADMIN_SERVER_DELETED,
            self::ADMIN_NODE_DELETED,
            self::ADMIN_NODE_CHANGES_RESUMED,
            // Which certificate authority the panel trusts for a node.
            self::ADMIN_NODE_CLUSTER_CA_UPDATED,
            self::ADMIN_NODE_CLUSTER_CA_HELD,
            self::ADMIN_NODE_CLUSTER_CA_APPROVED,
            // Whether tenant firewalls are enforced at all.
            self::ADMIN_CLUSTER_FIREWALL_APPROVED,
            self::ADMIN_ANCHOR_ENROLLMENT_KEY_CREATED,
            self::ADMIN_ANCHOR_ENROLLMENT_KEY_REVOKED,
            self::ADMIN_ANCHOR_ENROLLMENT_KEY_DELETED,
            self::ADMIN_ANCHOR_ENROLLMENT_KEY_UPDATED,
            self::ADMIN_ANCHOR_APPROVED,
            self::ADMIN_ANCHOR_REJECTED,
            self::ADMIN_ANCHOR_SELF_ENROLLED,
            self::ADMIN_ANCHOR_PANEL_KEY_ROTATED,
            self::ADMIN_ANCHOR_PANEL_KEY_RETIRED,
            self::ADMIN_ANCHOR_PANEL_KEY_REPLACED => AuditRetention::FOREVER,
            default => AuditRetention::STANDARD,
        };
    }

    /**
     * Nothing records this event any more. It stays a case so older log
     * entries still load, but it is not offered as a webhook subscription.
     */
    public function isRetired(): bool
    {
        return in_array($this, [
            self::ADMIN_LOCATION_CREATED,
            self::ADMIN_LOCATION_UPDATED,
            self::ADMIN_LOCATION_DELETED,
            self::ADMIN_ANCHOR_APPROVED,
            self::ADMIN_ANCHOR_REJECTED,
        ], true);
    }

    /**
     * Whether this event may be shown to a non-admin who can see the subject.
     *
     * Most events need no entry here: infrastructure events are hidden in practice because their
     * subject is a Node or a token that no client can reach, and server events are things the
     * owner is entitled to see. The exceptions below are events whose subject *is* client-reachable
     * but whose existence should not be.
     */
    public function visibility(): AuditVisibility
    {
        return match ($this) {
            // Reveals that the panel minted a token capable of impersonating the user.
            self::ADMIN_USER_SSO_TOKEN_GENERATED => AuditVisibility::ADMIN_ONLY,
            // Names physical nodes; which host a VM lands on is infrastructure
            // detail a client has no lever over and no need to see.
            self::ADMIN_SERVER_REHOMED,
            self::ADMIN_SERVER_MIGRATED,
            self::ADMIN_SERVER_GUEST_CONFIRMED,
            self::ADMIN_SERVER_MIGRATION_QUEUED,
            self::ADMIN_SERVER_MIGRATION_CANCELED,
            self::ADMIN_SERVER_MIGRATION_RESUMED,
            self::ADMIN_SERVER_IMPORTED => AuditVisibility::ADMIN_ONLY,
            // Names the previous owner, whom the new one has no reason to learn.
            self::ADMIN_SERVER_OWNER_CHANGED => AuditVisibility::ADMIN_ONLY,
            // Clients never see a server's tags.
            self::ADMIN_SERVER_TAGS_UPDATED => AuditVisibility::ADMIN_ONLY,
            // What staff may reach, and who is staff. Neither belongs in a customer's feed, and
            // the subject of a role change is a User a customer can never see anyway.
            self::ADMIN_USER_TYPE_CHANGED,
            self::ADMIN_USER_ROLE_CHANGED,
            self::ADMIN_ROLE_CREATED,
            self::ADMIN_ROLE_UPDATED,
            self::ADMIN_ROLE_DELETED => AuditVisibility::ADMIN_ONLY,
            default => AuditVisibility::CLIENT,
        };
    }

    /**
     * The properties of a client-visible event that only staff are told: the node and the storages,
     * for the same reason as above.
     *
     * @return list<string>
     */
    public function staffProperties(): array
    {
        return match ($this) {
            self::ADMIN_SERVER_CREATED => ['node'],
            self::ADMIN_SERVER_DISK_CREATED => ['storage_id'],
            self::ADMIN_SERVER_DISK_MOVED => ['from', 'to'],
            default => [],
        };
    }

    /** Every event that the pruner must never delete. */
    public static function retainedForever(): array
    {
        return array_values(array_filter(
            self::cases(),
            fn (self $event): bool => $event->retention() === AuditRetention::FOREVER,
        ));
    }
}

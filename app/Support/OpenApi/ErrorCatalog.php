<?php

namespace App\Support\OpenApi;

/**
 * Every `code` an error can have, for the API reference. ErrorCodesTest compares it with the code.
 *
 * A code stays once it's released: programs branch on it.
 */
final class ErrorCatalog
{
    /** What either API can answer. */
    public const COMMON = [
        // Any request
        'bad_request' => [400, "The request can't be read."],
        'invalid_json' => [400, "The body isn't valid JSON."],
        'unauthenticated' => [401, 'The token is missing, revoked or expired.'],
        'forbidden' => [403, "The account isn't allowed to do this."],
        'token_ability_missing' => [403, "The token doesn't have the ability this endpoint needs."],
        'token_not_accepted' => [403, 'This endpoint only works in the panel.'],
        'account_suspended' => [403, 'The account is suspended.'],
        'not_found' => [404, "There's no such record or address."],
        'api_version_missing' => [404, 'The address has no `/v1`, as before the version was part of it. The message has the new one.'],
        'method_not_allowed' => [405, "The address doesn't take this method."],
        'conflict' => [409, 'Another request changed the same thing at the same time. Try again.'],
        'body_too_large' => [413, 'The body is larger than the panel accepts.'],
        'unsupported_media_type' => [415, "The body isn't sent as JSON."],
        'validation_failed' => [422, "A field isn't valid. `errors` has a message for each."],
        'unknown_parameter' => [422, "The request has a field, sort or filter this endpoint doesn't take. `errors` names it."],
        'too_many_requests' => [429, 'Try again after `Retry-After`.'],
        'server_error' => [500, "Something failed in the panel. The cause is in the panel's log."],
        'unavailable' => [503, 'The panel is down for maintenance.'],
        'database_unreachable' => [503, "The panel can't reach its database. Try again later."],
        'redis_unreachable' => [503, "The panel can't reach Redis. Try again later."],

        // Idempotency keys
        'idempotency_key_in_progress' => [409, 'The first request with this key is still running. Try again after `Retry-After`.'],
        'idempotency_key_invalid' => [422, 'An `Idempotency-Key` is 1 to 255 characters.'],
        'idempotency_key_reused' => [422, 'The key was used for a different request.'],

        // Nodes
        'node_changes_paused' => [409, 'An administrator paused changes on the nodes.'],
        'node_without_quorum' => [409, "The node's cluster has no quorum, so Proxmox can't start servers."],
        'node_error' => [502, 'Proxmox refused what the panel asked for.'],
        'node_unreachable' => [503, "The node didn't answer. Try again later."],
        'anchor_address_missing' => [409, 'The panel has no address to reach the Anchor agent or relay on.'],
        'anchor_not_installed' => [409, 'The node has no Anchor agent.'],
        'anchor_unavailable' => [409, 'The Anchor agent or relay is offline or too old.'],
        'relay_outdated' => [409, "The relay is too old for the node's agent."],

        // Servers
        'server_not_found' => [404, "There's no such server, or the account has no access to it."],
        'server_busy' => [409, 'The server is being installed, restored, moved or deleted. Try again when that has finished. Also after an installation or a deletion that failed, which its `lifecycle` says.'],
        'server_locked' => [409, 'Another task on the node has the server, such as a backup or a shutdown. Try again when it finishes.'],
        'server_paused' => [409, "The server is paused, so its operating system can't be asked to shut down or restart. Send `resume` or `kill`. After a `resume`: it paused again at once, as when its storage is still full."],
        'server_suspended' => [409, 'The server is suspended.'],
        'server_flagged' => [409, 'The server has a problem an administrator has to resolve first.'],
        'guest_missing' => [409, "The server has no virtual machine: no image was chosen for it, it isn't created yet, or it was deleted in Proxmox."],
        'no_failed_installation' => [409, "The server's installation didn't fail, so there's nothing to try again."],
        'guest_not_recognized' => [409, "The virtual machine with the server's VMID may be another one's. An administrator has to settle it."],
        'guest_agent_unavailable' => [409, "The QEMU guest agent isn't running in the server."],
        'power_action_in_progress' => [409, 'The last power command is still running.'],
        'power_action_refused' => [409, "Proxmox didn't run the last power command."],
        'restore_incomplete' => [409, "The settings weren't applied after the last restore, so the server can't start."],
        'network_pending' => [409, "The server's last migration failed before its new network settings were written, so it can't start or move again. In the application API, `POST /servers/{server}/migration/resume` tries the steps that are left again."],
        'config_modified' => [409, "The server's configuration changed in Proxmox at the same time. Try again."],
        'no_running_rebuild' => [409, 'No rebuild is running.'],
        'rebuild_past_cancel' => [409, 'The rebuild is too far along to cancel.'],
        'server_build_not_saved' => [503, "The node didn't take the new limits. Nothing changed."],
        'hostname_not_saved' => [503, "The node didn't take the new hostname. Nothing changed."],

        // Disks and ISOs
        'server_disks_busy' => [409, "The server's disks are being changed or moved."],
        'iso_already_mounted' => [409, 'The ISO is mounted.'],
        'iso_already_unmounted' => [409, "The ISO isn't mounted."],
        'iso_link_refused' => [409, "The ISO's link leads to a private address, or can't be followed."],
        'iso_source_missing' => [409, 'The ISO has no link and no uploaded file.'],
        'no_iso_storage' => [409, 'The node has no storage for ISOs.'],
        'no_available_disk_interface' => [409, 'The server has no free slot for another disk.'],
        'disk_update_failed' => [503, "Proxmox couldn't change the disks."],

        // Firewall
        'firewall_busy' => [409, 'Another change to the rules is being saved. Try again.'],
        'firewall_rule_not_found' => [404, "There's no such rule."],
        'policy_locked' => [403, "Customers can't turn this policy off."],
        'policy_schedule_locked' => [403, "Customers can't change this policy's schedule."],

        // Backups
        'too_many_backups' => [409, 'The server has as many backups as its limit allows.'],
        'backup_storage_full' => [409, "The backups use all the storage the server's limit allows."],
        'backup_storage_unavailable' => [409, "The backup storage isn't available on the node."],
        'no_backup_storage' => [409, 'The node has no storage for backups.'],
        'backup_rate_limited' => [429, 'Too many backups in a short time. Try again after `Retry-After`.'],
        'backup_in_progress' => [409, 'The backup is still running.'],
        'backup_locked' => [409, 'The backup is locked.'],
        'backup_deletion_refused' => [409, "Proxmox didn't delete the backup."],
        'backup_protection_refused' => [409, "Proxmox didn't lock or unlock the backup."],
        'backup_not_restorable' => [409, "The backup failed or isn't finished."],
        'backup_missing' => [409, "The backup's file was deleted outside Convoy."],
        'backup_elsewhere' => [409, "The backup's file is on a node the server isn't on any more."],
        'backup_key_missing' => [409, "The backup is encrypted and the node doesn't have its key."],
        'backup_not_recognized' => [409, 'The backup is of another virtual machine. `details` can say which, for administrators.'],
        'backup_unreadable' => [409, "The panel couldn't read which virtual machine the backup is of."],
        'backup_has_no_disks' => [409, 'The backup has no disks to restore.'],
        'backup_storage_missing' => [409, 'The backup has a disk on a storage the node no longer has.'],
        'insufficient_storage' => [409, "The disks in the backup wouldn't fit on the node."],
        'server_not_stopped' => [409, 'Shut the server down before restoring, or send `shut_down`.'],
        'vmid_in_use' => [409, "Something else in Proxmox has the server's VMID."],
        'address_in_use' => [409, 'Another server has the address.'],
        'image_disk_missing' => [409, 'The image has no system disk.'],
        'image_source_missing' => [409, 'A disk of the image has no link and no uploaded file.'],
        'artifact_links_unsupported' => [409, "The storage for uploaded images can't make download links."],
        'no_import_storage' => [409, 'The node has no storage to import images on.'],
    ];

    /** What only the application API answers. */
    public const APPLICATION = [
        // Tokens and roles
        'application_token_required' => [403, 'The application API takes an application token, not a personal access token.'],
        'token_ip_not_allowed' => [403, "The token can't be used from this address."],
        'token_creator_blocked' => [403, 'The administrator who created the token lost their access.'],
        'permission_missing' => [403, "The administrator's role doesn't allow this."],
        'full_admin_required' => [403, 'Only a full administrator can do this.'],
        'full_access_token_required' => [403, 'Only a token with full access can do this.'],
        'role_built_in' => [409, "Built-in roles can't be deleted."],
        'role_in_use' => [409, 'Accounts have the role.'],

        // Accounts
        'user_owns_servers' => [409, 'The account owns servers.'],
        'user_suspended' => [409, 'Nobody can sign in as a suspended account.'],
        'user_is_guest' => [409, 'Nobody can sign in as a guest account.'],
        'guest_cannot_be_admin' => [422, "A guest account can't have an admin role."],

        // Servers
        'no_unique_vmid' => [409, 'No VMID is free on the node.'],
        'no_unique_uuid_combo' => [409, "The panel couldn't make an unused UUID. Try again."],
        'insufficient_addresses' => [409, "The node's pools don't have enough free addresses."],
        'address_taken' => [409, 'Another server took one of the addresses. Choose again.'],
        'cannot_modify_primary_disk' => [409, "The primary disk is changed with the server's limits."],
        'cannot_shrink_disk' => [422, "Disks can grow but can't shrink."],
        'disk_resize_failed' => [503, "Proxmox couldn't resize the disk."],
        'no_settings_to_apply' => [409, 'No restore is waiting for its settings.'],
        'guest_already_recognized' => [409, "The panel recognizes the server's virtual machine."],
        'next_vmid_retrieval_failed' => [503, "The panel couldn't get a free VMID from Proxmox."],

        // Migrations and imports
        'migration_refused' => [409, "The server can't move there. `message` says why."],
        'migration_past_cancel' => [409, 'The migration is too far along to cancel.'],
        'no_running_migration' => [409, 'No migration is running.'],
        'no_failed_migration' => [409, 'The server has no failed migration.'],
        'migration_unfinished' => [409, "The server's VM is on its new node already, and Convoy couldn't switch the server over to it. Resume the migration first."],
        'nothing_to_resume' => [409, 'The server has no failed migration with steps left to try again.'],
        'node_not_accepting_servers' => [409, "The node isn't taking new servers."],
        'disk_being_moved' => [409, "One of the server's disks is being moved."],
        'server_without_os' => [409, "The server has no operating system yet, so there's nothing to move."],
        'import_refused' => [409, "The virtual machine can't be imported. `message` has the reason's name."],
        'import_stale' => [409, 'The virtual machine changed since the preview. Read it again.'],

        // Nodes and storages
        'node_has_servers' => [409, 'The node has servers.'],
        'node_migration_running' => [409, 'A server is migrating to or from the node.'],
        'storage_in_use' => [409, 'Servers have disks on the storage.'],
        'storage_has_backups' => [409, 'The storage has backups. Send `delete_backups` to remove them, too.'],
        'cluster_unknown' => [422, "The panel couldn't read which cluster the node is in."],
        'no_certificate_waiting' => [409, 'The node has no new certificate authority to accept.'],
        'anchor_too_old' => [409, "The node's Anchor agent is too old for this."],
        'anchor_unreachable' => [503, "The panel can't reach the node's Anchor agent."],
        'enrollment_key_active' => [409, 'Revoke the enrollment key before deleting it.'],
        'enrollment_key_inactive' => [409, 'The enrollment key was used up or revoked, or has expired.'],
        'relay_bundled' => [409, 'The relay is part of the panel install.'],
        'relay_in_use' => [409, 'Nodes use the relay.'],
        'tls_error' => [503, "The node's certificate isn't trusted."],
        'certificate_expired' => [503, "The node's certificate has expired."],
        'connection_refused' => [503, 'The node refused the connection.'],
        'no_ipv6' => [503, 'The node has an IPv6 address and the panel has no IPv6.'],
        'timeout' => [503, "The node didn't answer in time."],
        'dns_error' => [503, "The node's name doesn't resolve."],
        'token_invalid' => [503, "Proxmox didn't accept the node's API token."],
        'anchor_token_rejected' => [503, "The node's Anchor agent didn't accept the panel."],
        'token_missing_permissions' => [503, "The node's API token doesn't have the permissions it needs."],
        'agent_unavailable' => [503, "The node's Anchor agent isn't running."],
        'clock_skew' => [503, 'The clocks of the node and the panel differ too much.'],
        'proxmox_unreachable' => [503, "The node's Anchor agent can't reach Proxmox."],
        'other' => [503, "The node couldn't be reached for another reason. `message` has it."],

        // Networks and addresses
        'network_interface_in_use' => [409, "Servers use the network's addresses."],
        'nat_network_pool' => [409, "The pool belongs to a NAT network and can't be changed by itself."],
        'address_pool_in_use' => [409, "Servers use the pool's addresses."],
        'address_block_in_use' => [409, "Servers use the block's addresses."],
        'address_not_available' => [409, 'Only an available address can be reserved.'],
        'address_not_reserved' => [409, "The address isn't reserved."],
        'address_reserved_by_system' => [409, "The block's network, gateway and broadcast addresses stay reserved."],
        'address_held_for_migration' => [409, 'The address is held for a server that is migrating.'],
        'sdn_change_failed' => [502, "Proxmox didn't apply the network change."],
        'firewall_already_on' => [409, "The cluster's firewall is on."],
        'firewall_being_turned_on' => [409, "The cluster's firewall is being turned on."],

        // Images and ISOs
        'image_version_in_use' => [409, 'Servers were built from the version. Retire it instead.'],
        'image_name_taken' => [409, 'Another image in the group has the name.'],
        'template_not_found' => [404, "The catalog doesn't have the image."],
        'catalog_invalid' => [422, "The image catalog isn't valid."],
        'catalog_schema_unsupported' => [422, 'The image catalog has a format this panel version can\'t read.'],
        'catalog_unreachable' => [503, "The panel couldn't reach the image catalog."],
        'invalid_iso_link' => [422, "The link can't be reached or isn't an ISO."],
        'not_an_iso' => [422, "The file isn't an ISO."],
        'image_format_unsupported' => [422, "The file isn't a disk image in a format Proxmox can import."],
        'upload_too_large' => [422, 'The file is larger than the panel accepts.'],
        'upload_checksum_mismatch' => [422, "The file doesn't have the checksum that was sent."],
        'upload_offset_missing' => [422, 'Send `Upload-Offset` with the byte the chunk starts at.'],
        'upload_offset_mismatch' => [409, "The chunk doesn't start where the upload is. Read its `offset`."],
        'upload_chunk_incomplete' => [409, "The chunk didn't arrive whole. Read the upload's `offset`."],
        'upload_incomplete' => [409, 'Parts of the file are missing.'],
        'upload_lost' => [409, 'The parts are gone. Start the upload again.'],
        'upload_not_yours' => [403, 'Somebody else started the upload.'],

        // Settings
        'mail_test_failed' => [422, "The test email couldn't be sent. `message` has the reason."],
        'update_check_failed' => [503, "The panel couldn't look for a new version."],
    ];

    /** What only the client API answers. */
    public const CLIENT = [
        'personal_token_required' => [403, 'The client API takes a personal access token, not an application token.'],
        'guest_access_only' => [403, 'A guest account can only use servers that are shared with it.'],
    ];

    /** What only the sign-in and security pages of the panel get, which take no token. */
    public const PANEL_ONLY = [
        'csrf_token_mismatch', 'identity_confirmation_required', 'own_account', 'own_credentials', 'own_session',
        'email_confirmation_invalid', 'reset_link_invalid', 'invite_invalid', 'second_factor_already_set',
        'invalid_authentication_method', 'invalid_authenticator_attestation_response', 'invalid_passkey',
        'invalid_passkey_json', 'invalid_passkey_public_key_credential', 'passkey_request_expired',
        'oauth_account_not_provisioned', 'oauth_identity_already_linked', 'oauth_link_required', 'oauth_provider_not_enabled',
    ];

    /** The codes of an API as a Markdown table, by status. */
    public static function table(string $api): string
    {
        $codes = [...self::COMMON, ...($api === 'client' ? self::CLIENT : self::APPLICATION)];
        uasort($codes, fn (array $a, array $b): int => $a[0] <=> $b[0]);

        $rows = array_map(
            fn (string $code, array $entry): string => "| {$entry[0]} | `{$code}` | {$entry[1]} |",
            array_keys($codes),
            $codes,
        );

        return implode("\n", ['| Status | `code` | |', '| --- | --- | --- |', ...$rows]);
    }
}

# Changelog

This file is a running track of new features and fixes to each version of the panel released starting with `v2.0.0`.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project
follows [Semantic Versioning](https://semver.org) guidelines.

## Unreleased

Convoy now checks that a VM is the server's own before it changes, restores, migrates or deletes it. Backups work on a
Proxmox Backup Server, several servers can be migrated at once, and `convoy restore` puts a backup of the panel back.
The API has a version in its addresses, the same names everywhere and a code for every error, so scripts and billing
modules have to be changed.

### Before you upgrade

- **Change your integrations.** Scripts, billing modules and webhook receivers need the new addresses and names, bodies
  sent as JSON, and the new signature check. What the API ignored before, such as a misspelled field, it refuses now.
  The first entries under Changed list all of it.
- **Check the encryption in Settings → Mail.** With STARTTLS, no mail goes out if the mail server doesn't offer it. Turn
  it on there, or pick None.
- **Check Load balancer on each node's Storages page**, which is called Backup order from now on. The order was saved
  but not used, so backups can start to go to another storage.
- **Update Anchor first on nodes whose Proxmox has a public certificate**, such as one from Let's Encrypt, if their
  address in Convoy isn't a name in it. With an older Anchor they're Unreachable after the upgrade.
- **Check scripts that delete nodes and storages.** A storage with backups on it needs `delete_backups`. Deleting a node
  with its servers, or a storage with its backups, needs the permission to manage servers, or `servers:write` for an API
  token.
- **Check ISOs on a private network.** Their links are checked before each download, so the host has to be in
  `OUTBOUND_ALLOWED_HOSTS`.

After the upgrade:

- **Reload every open tab of the panel.** Until then it shows errors.
- **Look at Needs attention on the dashboard.** Servers whose VM Convoy can't recognize are flagged within an hour.
  Convoy changes nothing on such a VM until you confirm that it's the server's.
- **Update Anchor on each node** with `apt update && apt install --only-upgrade anchor`. Nodes keep working with an
  older one, but some entries below need Anchor 0.1.0-alpha.7. With it, servers on networks made with Create NAT network
  can no longer open the node's own ports. If a node's Anchor runs without HTTPS behind a proxy on another machine, read
  Anchor's release notes first.
- **Decide who sends bandwidth emails.** Owners get one at 80% and one at the limit. If your billing system sends its
  own, turn them off in Settings → Bandwidth.

Paths such as `/servers/{server}` in this section are below `/api/application/v1`.

### Security

- **Everything done to a server could happen to another VM.** When a server's VM was deleted in Proxmox and another one
  took its VMID, power actions, backups, settings, the firewall, rebuilds, migrations and deletion went to that VM, also
  when the customer did them. Convoy now compares the VM's UUID with the server's first. If they differ, it refuses with
  `guest_not_recognized` and flags the server. A migration checks the VM on both nodes. Servers without a recorded UUID
  get theirs within an hour when the VM has an IP or MAC address that Convoy gave the server. The others are flagged
  until an administrator confirms the VM with "This is its VM" on the server's page. Its owner no longer sees the other
  VM's graphs and state, but that the server isn't available. The API returns `is_guest_unrecognized` on a server.
- **A restore could give a customer another VM's disk.** A backup made while another VM had the server's VMID was of
  that VM. Convoy now reads the VM's UUID from the backup first and refuses one that isn't the server's or can't be
  read. The list says "Not recognized". Backups from before a rebuild on an older version can have a UUID that Convoy
  doesn't know. An administrator can check and confirm those, once for all of the server's backups with that UUID. The
  API answers 409 with `backup_not_recognized` or `backup_unreadable`, takes `confirm_guest` from administrators, and
  returns `is_unrecognized` for each backup.
- **Servers can be kept off the node they run on.** A server behind a NAT network or a routed bridge could open SSH, the
  Proxmox login and Anchor on its node, and the tailnet or VPN of a node that has one. With Anchor 0.1.0-alpha.7 or
  later:
  - Networks made with Create NAT network are blocked by default. The ones you have are blocked once none of their
    servers uses the node for DNS. Until then the Network page says how many it waits for.
  - For your own bridges, the Network page and the node's overview say when servers can reach the node. Block access to
    the node is in the bridge's menu. The dialog lists the servers that use the node for DNS and can give them other
    nameservers. The block then waits until they have restarted. An address you manage the node from can keep its
    access.
  - Ping, DHCP, IPv6 autoconfiguration and internet access keep working.
- **Servers on a new NAT network can't reach each other** over their private addresses, unless you tick Servers can
  reach each other. This needs Proxmox VE 8.3 and Anchor 0.1.0-alpha.7 or later. With an older Anchor they still can by
  way of the node, and the Network page says so. Existing networks stay as they are, and Edit changes them.
- **A node's certificate has to be its own.** The panel accepted any certificate a public CA had issued, for any name.
  It now accepts one from the cluster's own CA, or a public one for the node's exact name. The same goes for custom
  Anchor addresses and consoles.
- **Links that open an account were in the web server's log**: the tokens of password resets and invitations and the
  codes of single sign-on. The log leaves them out now, and `convoy support` removes them from logs written before.
- **A customer's firewall rules could end up above a locked policy** when several were added at the same time, and
  stayed there. Changes to a server's rules now run one at a time, and each puts the policies back on top.
- **A password in a webhook's URL was shown to every admin who can read webhooks.** It's hidden now.
- **Managing nodes was enough to delete a node with all its servers, or a storage with its backups.** Both also need
  Manage servers now.
- **What was filled in for an install that failed is only shown to who filled it in.** The license and API keys in it
  could be read by everybody who may reinstall the server, and by its next owner.
- **An ISO's link could send a node to an internal address.** The panel checked the link when it was saved, but not
  where it redirects to. It checks both before each download now.
- **Customers no longer see Proxmox's own errors, or the names of nodes and storages.** They were in the answers for
  backups, power commands, ISOs, images and the console, and in a server's activity.
- **Admin roles and API tokens no longer read more than their permissions say.** The dashboard names servers only with
  View servers, and lists of addresses only their servers' names without it. Email addresses are only shown with View
  accounts. Without access to servers, the API no longer tells which ones exist.

### Added

- **`convoy restore` replaces the panel's database with a backup.** The file is checked and loaded next to the current
  database first, so one that's damaged, from a newer release or made with another `APP_KEY` changes nothing.
  `convoy restore --undo` puts the old database back, and no `convoy` command starts an older release on the database of
  a newer one.
- **A restored panel waits before it changes anything on the nodes.** Its data is older than the nodes, so it used to
  stop servers and rewrite port forwards by itself. Now every admin page says that changes are paused. Compare servers
  lists servers whose VM is gone, VMs that Convoy has no server for, and what the panel would change. Continue ends the
  pause. If you restore a database of your own by hand, run `convoy artisan nodes:pause-changes` before you start the
  panel. If you go back to 6.0.0-alpha.8 or older, which can't pause, `convoy restore` says so before it asks.
- **Backups on a Proxmox Backup Server can be restored and deleted**, which failed before. Toward a server's backup
  storage they count what they added, since the backup server stores data it already has only once, or their full size
  when that isn't known. The storage's page warns when two nodes that aren't in one cluster use the same namespace, and
  when Proxmox deletes backups by a retention rule of its own. See
  [docs/configuration.md](docs/configuration.md#proxmox-backup-server). The API and the webhooks return `added_size`
  next to `size`.
- **Migrate several servers to one node.** Select them in Servers, which has a Node filter now, or take all of a node's
  from its page. The dialog says which keep their addresses, which get new ones, how many backups stay behind, and which
  can't move, and why. They move one after another, and one that waits can be taken out. In the API: `POST` and
  `DELETE /servers/migrations`.
- **Pick the storage and network a server moves to.** Migrate used to refuse a node that names them differently. The
  dialog lists what changes: the storage, each address, the forwarded ports and the backups that stay behind.
- **Cancel a migration** until the old VM is deleted. The copy is removed and the server starts on its old node. While a
  node doesn't answer, the page says for how long and when the migration is undone. In the API:
  `DELETE /servers/{server}/migration`.
- **A migration checks the disk space it needs.** One without shared storage goes through the system disks of both
  nodes. It's refused with the numbers when they don't have room, before the server is stopped. Needs Anchor
  0.1.0-alpha.7. With an older one the dialog warns that Convoy can't tell.
- **Needs attention on the dashboard covers more.** It starts with the nodes that don't answer, with their servers and
  when they were last seen. It also lists:
  - clusters without quorum, and nodes that miss a firewall policy, with the reason
  - servers that didn't start after their node did, or whose VM is gone
  - storages that are offline, as the storage pages say too, or at least 85% used, and address pools with less than a
    tenth of their addresses left
  - webhooks whose last three attempts failed, and background jobs that have stopped
  - on the panel's own machine, a disk that's over 90% full, a certificate of your own that expires within 14 days, and
    a proxy that isn't in `TRUSTED_PROXIES`
- **Servers that didn't come back after a node restart.** Proxmox gives up on a server that it can't start at boot, for
  example because its storage isn't up yet. Needs attention lists the ones that ran before, with the reason, Start and
  Start all. Convoy doesn't start any by itself. `GET /overview` returns them as `missed_starts`, and each gets a
  `server.power.start-missed` event.
- **A server whose VM is gone from its node says so.** It's flagged with its VMID and node, with links to restore a
  backup or delete the server, and the customer sees that it's unavailable. Its state, power actions and console are
  refused with `guest_missing`. The node's page also counts the VMs that aren't in Convoy, with a link to import them.
  When there's a VM with the server's UUID on another node or with another VMID, the server's page and Compare servers
  say where it is and whether it runs, and link to its import too. After restoring a panel backup from before a
  migration, that's the server's VM. It can also be an old copy, so check it first. The import takes over the old
  server's addresses. In the API: `guest_locations` on `GET /servers/{server}`.
- **Stop new servers and Move servers on a node's page.** The node list and Migrate mark a node that takes no new
  servers. In the API: `PATCH /nodes/{node}` with `is_accepting_servers`, which changes only the fields you send.
- **A notice when a cluster has no quorum.** Start, Restart and Rebuild are refused with `node_without_quorum`, and so
  are migrations, before anything is shut down. The API returns `has_quorum` on a node.
- **Nodes follow the panel to a new address by themselves**, also when the old one no longer leads to the panel. After a
  move to another domain they never learned the new one. A node that can't reach it tries again every 15 minutes, or at
  once with Try again under Connectivity. If it can't be told, its page shows the address it still calls and a command
  to run on it. Needs Anchor 0.1.0-alpha.7.
- **Proxmox VE and Anchor versions on the Nodes page.** Each node shows both, with a mark when an update is available.
  Kernel and QEMU updates are marked too, other packages are counted, and a node says when it has to restart for its new
  kernel or has no Proxmox repository. Click the mark for the versions, the commands to run and the Anchor release
  notes. The Updates filter lists the nodes to update. Convoy asks each node every 15 minutes, and checks GitHub for
  Anchor releases. The API returns `pve_version`, `pve_update` and `agent_update` on a node, and takes
  `filter[updates]=anchor,proxmox,kernel,qemu`.
- **Update notices on the dashboard for Anchor and Proxmox VE**, with the names of the nodes, for admins who can see
  nodes. Anchor's says when it fixes a security problem. Each admin can dismiss a notice. It comes back for a newer
  version, or when another node needs the security update.
- **Webhook events named after what happened.** There are 21, such as `server.ready`, `server.suspended`,
  `server.moved`, `backup.failed`, `bandwidth.exceeded` and `node.unreachable`. The ones about a server carry the
  server, its customer and your own IDs, and after a failure `failed_step`, `error_code` and `error_message` in
  `deployment`. The audit log's events are in a second list with a search. The six names from before, such as
  `server.installation.completed`, are still sent, so a webhook for `server.*` or `*` gets both.
- **Failing webhooks are easier to see and stop.** A delivery shows when it's tried next, and can be sent again without
  waiting. Disabling a webhook stops the retries that are waiting, and a `Retry-After` from the receiver is honored.
- **Bandwidth for customers.** Overview shows what a server used this month, what's left, when the quota starts over,
  and whether its speed is limited or its network turned off at the limit. The card and the server lists mark a server
  from 80% on. The owner gets an email at 80% and at the limit, once each until the quota starts over. The API returns
  `bandwidth_resets_at` and `effective_overage_penalty`.
- **Past months of bandwidth.** The panel keeps two years of finished months. `GET /servers/bandwidth` has every
  server's usage in one call, `GET /servers/{server}/bandwidth` one server's months, and the `bandwidth.reset` webhook
  the total of the month that just ended.
- **A reason for a suspension.** Suspending asks for one, which the customer reads in the panel, and can email the
  owner. The admin's page shows who suspended the server, when and why. In the API, send `reason` and `send_email`.
  Without `send_email` no email goes out. `POST /users/{user}/suspend` takes a `reason` for all of a customer's servers.
- **Shut down and restore.** Restoring a running server takes one step: Convoy shuts it down, restores the backup and
  starts it again, also when the page is closed. It gets five minutes to shut down and can be forced off meanwhile. If
  it keeps running, nothing is restored. The page shows the restore's progress. The API takes `shut_down`, and a
  restore's deployment has `backup_name`.
- **Backups that can't be restored are marked.** One whose archive is gone says Missing, checked every hour, and one
  that stayed on another node after a migration says so. The API returns `is_missing`, `is_left_behind` and, for
  administrators, `left_on_node` for a backup, and `backups_left_behind` for a node a server could move to.
- **Locked backups are protected in Proxmox**, so neither its retention rules nor a prune job on a backup server delete
  them. Backups that were locked before get it within an hour.
- **Owners are told when a migration changes their server's addresses.** They get one email with the new and old values,
  and the server's page shows them until it's dismissed, forwarded ports included. The audit log has
  `server.addresses.changed`.
- **`convoy reset-access <email>` for someone who is locked out.** It prints a new temporary password. `--disable-2fa`
  also turns off two-factor sign-in, `--admin` makes the account a superadmin, and `--keep-password` leaves the password
  as it is.
- **`convoy artisan tokens:revoke <name>`** revokes an application token without the panel. `--id` chooses one when
  several have the name.
- **"Sign in as" has a way back.** A bar says whose account you're in, with a button back to your own. The audit log
  says "Anna Smith, as Wanda Weber". The customer's activity and sessions say "Staff", or the name if the panel is set
  to show it.
- **What waits for a restart.** Every page of a server lists the changes that only count after one, with a Restart
  button. The API has them in `pending_changes`. Restarting from inside the server counts for its password, SSH keys,
  hostname, nameservers and addresses.
- **Follow a server from its admin page.** It shows the steps of an install, rebuild, restore or deletion as they run,
  and who a server without a system is waiting for. A failed deletion can be started again there. A failed install can
  be tried again with its form filled in, except for the password.
- **Cancel a rebuild** while its image downloads. Until that's done nothing is erased and the old system keeps working.
  In the API: `DELETE /servers/{server}/settings/reinstall`. The rebuild ends as `failed` with the `error_code`
  `canceled`, and the webhook is `server.reinstall_canceled`.
- **Server tags.** Tag a server in New server, Import servers, a preset or Build & limits, tag several at once from the
  servers list, or send `tags` in the admin API. Import offers the tags the VM has in Proxmox. Only admins can see or
  change them. The panel copies them to the VM's tags in Proxmox.
- **Policies for tagged servers.** A firewall or backup policy can cover the servers with a tag, on any node. The fields
  for tags show the policies they bring. A firewall policy names the nodes that don't have its latest version yet, and
  Convoy tries those again when the node is back and every 15 minutes.
- **Add pool sets up everything at once**: the network, the gateway, what each server gets, and the node, network
  interface and VLAN that use it. Networks are entered as `203.0.113.0/24`, in Add block and Edit block too.
  `POST /address-block-groups` takes `cidr`, `gateway`, `prefix_length_to`, `network_interface_id` and `vlan_tag`.
- **Nameservers in Settings**, for servers whose pool and node have none of their own. They start as Cloudflare's and
  Quad9's. Such servers used to get the node's own, which they often can't reach.
- **How to set up a second address.** Cloud-init sets up one address of each version. The server's pages say "Set up in
  the OS" next to the others and show the commands for Debian and Ubuntu. The API returns `is_primary`.
- **More in New server.** The Owner field can create an account for a name it doesn't find. An SSH key can replace the
  password. On a node with VLANs, the form takes the network with free addresses and asks only when several would do. At
  the end it shows the address, the user and the password to copy, and Create another keeps the rest of the form. A
  preset can be duplicated from its menu.
- **Generate a password or a passphrase** in New server, Rebuild, Security and Add user. The menu beside it sets the
  length and the parts.
- **More on the servers list.** The Address column shows how to reach a server, such as the forwarded SSH port of one
  behind NAT. Filter by owner or node, suspend several at once, and suspend or migrate from a row's menu. A server in
  the API has `address`, and for staff all of its `addresses` and its `owner`.
- **Search finds servers by what you were given.** The admin's server search also takes an IP address, a network, the
  VMID, and the owner's name or email. Customers find theirs by name, hostname or IP address.
  `GET /address-block-groups/addresses` searches the addresses of every pool.
- **Everything in the command menu.** Ctrl+K lists every page you can open, settings included, and knows other words for
  them, such as ssh or reinstall. It finds nodes, users and IP addresses for staff, and can open the console, change the
  theme and sign out.
- **The audit log answers who did what to a server.** It can be filtered by user, server and dates, each entry links to
  what it's about, and a server's admin pages have an Activity page.
- **Sort the other lists.** Nodes, storage, IPAM block groups, their nodes and addresses, images, ISOs, provisioners,
  relays, roles, API tokens, webhooks and their deliveries, a storage's contents and a server's backups sort by their
  column headers, as Users did. Servers also sort by hostname, owner and node. A third click on a header goes back to
  the list's own order. On a phone, a Sort menu above the rows does the same. The API takes the same sorts, such as
  `sort=-memory` on nodes.
- **Select a whole list of servers or addresses.** A selection stays when you change pages, and one click selects every
  row the search and filters find.
- **Share a server at a level**: Full access, Power and console, or View only. The separate permissions are under
  Custom.
- **Mount and restart.** Mounting an ISO asks whether to restart the server from it and open the console, or only mount
  it. The console waits until the server has restarted, also when its node has to download the ISO first. Once the ISO
  is ejected, the server starts from its disk again. The API takes `restart`.
- **Large ISO uploads.** ISOs are uploaded in parts, like images, so PHP's upload limit doesn't apply. An interrupted
  upload can be resumed or canceled.
- **The console on a phone.** A tap opens the phone's keyboard, with Esc, Tab, Ctrl, Alt, the arrows and Paste in a bar
  on top of it. A finger scrolls the terminal.
- **The panel fits a phone better.** It can be added to the home screen and opens full screen from there. Back closes an
  open dialog, sheet or menu instead of leaving the page. Tables show two or three lines per record without scrolling
  sideways. Firewall rules and the boot order can be reordered, graphs read with a finger, and the server's name and
  state stay in the top bar.
- **A complete API guide.** [docs/api.md](docs/api.md) covers lists, units, installations, plan changes, suspension,
  traffic and errors, and [docs/billing-module.md](docs/billing-module.md) has a working billing module. The OpenAPI
  documents can be downloaded with an API token.
- **Every API error has a `code`**, and the API reference lists all of them with what they mean. Some have `details`
  too.
- **Sign-in links can open a page.** `generate-sso-token` takes `redirect`, such as `/servers/<uuid>`. A link that was
  used or has expired leads to the sign-in page, which says so, instead of an error page.
- **A plan change takes a preset.** `PATCH /servers/{server}/settings/build` takes `server_preset_uuid`, as creating a
  server does.
- **Setup steps on a new panel's dashboard**: add a node, IP addresses, an image, mail, which can be skipped, and a
  server. The list goes away when all are done.
- **Your own certificate.** Put `panel.crt` and `panel.key` in `/opt/convoy/tls`, set `CONVOY_AUTO_HTTPS=off` and run
  `convoy up`.
- **The installer takes `--behind-proxy`**, which leaves ports 80 and 443 to a proxy on the same machine. The docs have
  examples for Caddy and Traefik too.
- **Accept a self-signed certificate**, in Settings → Mail. Mail is still encrypted.
- **Passkeys and a new domain.** A passkey works only at the domain it was made at. Signing in now says so and asks for
  a recovery code, and `convoy up` says how many accounts need one before it moves the panel. Passkeys are no longer
  offered at an IP address, where browsers refuse them.
- **Smaller additions.** Emails have a plain text part. The firewall form has a search for services, with SSH, HTTP and
  DNS on top. The audit log records nodes that stop answering and come back, and servers that used 80% and all of their
  bandwidth. An open image group is in the page's address. The panel has a `favicon.ico`, a Skip to content link and
  `/.well-known/change-password` for password managers.

### Changed

- **Breaking: API addresses have a version, names are the same everywhere, and lists have one shape.** Scripts, billing
  modules and webhook receivers have to change these:

  | Before | Now |
  | --- | --- |
  | `/api/application/...` | `/api/application/v1/...` |
  | `/api/client/...` | `/api/client/v1/...` |
  | `externalId`, `createdAt` and all other names in answers | `external_id`, `created_at`: always `snake_case` |
  | `externalId`, `userId`, `occurredAt` and others in webhooks | `external_id`, `user_id`, `occurred_at` |
  | `2026-12-24T12:00:00Z` as a webhook's `occurredAt` | `2026-12-24T12:00:00.123+00:00`, with milliseconds |
  | `items` of a list with pages | `data`, still with `pagination` next to it |
  | An answer without `data`, such as a short list or an upload | The same under `data` |
  | `backupCount` and `backupSize` next to a server's backups | `meta.backup_count`, `meta.backup_size` |
  | `invite` and `failed_servers` next to `data` | `meta.invite`, `meta.failed_servers` |
  | A server's `cpu`, `memory` and `disk` | `limits.cpu`, `limits.memory`, `limits.disk` |
  | `bandwidthLimit`, `speedLimit` | `limits.bandwidth`, `limits.speed_limit` |
  | `backupCountLimit`, `backupSizeLimit` | `limits.backups.count`, `limits.backups.size` |
  | `networkInterfaceId`, `vlanTag` | `limits.network_interface_id`, `limits.vlan_tag` |
  | The same fields in `PATCH /servers/{server}/settings/build` | Under `limits`, with these names |
  | `address_ids` there | `limits.addresses` |
  | A preset's sizes in MiB and GiB, its speed in MB/s | Bytes, with the names of a server's `limits` |
  | A storage's `committedByConvoy` | `allocated_by_convoy` |
  | `serversCount: 0` where nothing was counted, such as in a server's `node` | Left out |
  | `enabled` in a firewall rule that you send | `is_enabled` |
  | `order` for `PUT /servers/{server}/settings/hardware/boot-order` | `boot_order` |
  | `link` for `POST /isos/query-remote-file` | `url` |
  | `oidc_label` for `PUT /settings/oauth` | `providers.oidc.label` |
  | `google`, `github`, `gitlab` and `oidc` in `GET /settings/oauth` | The same under `providers` |
  | `agentUrlOverride`, `panelUrlOverride` in `GET /nodes/{node}/connectivity` | `agent_public_url`, `agent_panel_url_override` |
  | `sort=baseIp`, `sort=inUse` | `sort=base_ip`, `sort=in_use` |
  | `filter[externalId]`, `filter[adminRoleId]` | `filter[external_id]`, `filter[admin_role_id]` |
  | `filter[node]` of the firewall and backup policies | `filter[node_id]` |
  | `filter[subject_type]` of the audit log with the name of a PHP class | `server`, `user` and so on, as in its entries |
  | 20 backups a page, and 25 deliveries or entries of a server's activity | 50 like every other list, and up to 100 |
  | 400 when something can't be done, such as `too_many_backups` | 409 for the state it's in, 422 for what was sent |
  | 200 for a new user or subuser who gets an invite | 201 |
  | `[]` for an empty map, such as an audit entry's `properties` | `{}` |

  An address without the version answers 404 with the code `api_version_missing` and says where it is now. Fields with
  their old names are refused with `unknown_parameter`, so a call that wasn't changed fails instead of doing half.
  Presets are converted by the update.
- **Breaking: the API refuses requests with mistakes instead of ignoring them.**
  - A `sort` or `filter` a list doesn't have is a 422 with the code `unknown_parameter`, and names the ones it has. Many
    lists ignored `sort` before, and those without pages ignored both and returned everything.
  - With an API token, a field the endpoint doesn't take is a 422 with the same code, and so is any other parameter of
    a list with pages. That goes for deletions too, where a misspelled `no_purge` deleted the virtual machine.
  - A filter without a value is a 422. It used to return the whole list.
  - A filter with a value that can't match, such as `filter[user_id]=abc` or `filter[status]=nope`, is a 422. It used to
    return an empty list.
  - A `page` or `per_page` that isn't a number is a 422.
  - A disk size that isn't a whole number of GiB is a 422, which also catches one sent in GiB instead of bytes.
  - A body that isn't valid JSON is a 400. One that isn't sent as JSON is a 415, except for uploads. Forms were read,
    and other types ignored.
- **Breaking: `Convoy-Signature` has two `v1` signatures for 24 hours after you rotate a webhook's secret**, one with
  each secret. Accept a delivery if either matches. The example in the API guide does.
- **Breaking: mail is encrypted the way the setting says.** With STARTTLS, the panel no longer sends to a server that
  doesn't offer it. It used to send in the clear without saying so. None never encrypts now. It used STARTTLS when the
  server offered it.
- **Breaking: deleting a storage with backups takes `delete_backups`.** The dialog says how many backups leave Convoy
  with it and asks for the storage's name. Without `delete_backups` the API answers 409 with `storage_has_backups`. A
  storage that a server's disk is on can't be deleted at all (`storage_in_use`), and neither can one that a backup is
  running to (`backup_in_progress`).
- **Breaking: a rebuild says which disks it erases.** It has always deleted every disk, but the page only mentioned the
  system disk. Now it lists them all with their sizes. In the API, `POST /servers/{server}/settings/reinstall` answers
  202 with `erased_disks` instead of an empty 204, and `GET` on the same path lists them beforehand.
- **Breaking: a NAT network made over the API separates its servers.** Send `is_isolated: false` to
  `POST /nodes/{node}/network-interfaces/nat` to let them reach each other. Network interfaces return `is_isolated`, and
  a node's own list `node_access`. `PUT .../network-interfaces/{id}/node-access` blocks or allows access to the node.
- **Breaking: turning off two-factor for a user removes their passkeys too**, also with
  `DELETE /users/{user}/two-factor`. A passkey counts as a second factor, so the account was still asked for one.
- **Breaking: ISOs over the API.** `POST /isos/uploads` takes `file_name` and `size` instead of the file, and answers
  with an upload to send the parts to, the same as `images/uploads`. Mounting answers with `state`, such as `mounted`,
  `at_restart` or `copying`, instead of an empty 204. `GET` and `DELETE .../settings/hardware/media` list and eject what
  is in the drives.
- **The admin area shows a limited role only what it can use.** Buttons, menu items, pages and tabs that the role
  doesn't include are left out, and forms it can only read are disabled. A page opened by its address says that the role
  doesn't include it. Before, the API refused the click, or the page said to check your connection.
- **A node that is down no longer slows the panel.** After two failed connections, everything about that node says so at
  once, and Convoy keeps checking on its own. The API answers 503 with `node_unreachable`. Scheduled syncs skip the
  node, and the log has one line for the outage.
- **Scheduled syncs and webhooks have their own queues**, `sync` and `webhooks`, so power actions, installs and backups
  don't wait behind them. At most two deliveries of one webhook go out at a time. If you run Horizon yourself, restart
  it. `HORIZON_MAX_PROCESSES` limits the worker processes. Without it they follow the machine's memory, 60 at most.
- **More requests at once.** PHP runs up to 32 threads when the machine has the memory, instead of two per core.
- **A node whose Proxmox can't be controlled is Unreachable**, with the reason, instead of Online.
- **Restart and Shut down give a server five minutes** instead of 30 seconds. After 30 seconds the page shows how long
  it has waited, with **Force restart** or **Force off**. Nothing is forced otherwise. A server that shuts down later is
  still started again if it does so within an hour. Suspending, deleting and rebuilding don't wait. In the API, `kill`
  and `reset` are accepted meanwhile, and a server's state has `pending_power_action.waited_seconds` and
  `last_power_action.timed_out`.
- **A rebuild downloads the operating system before it deletes the old one.** If the download fails, the server goes on
  as it was.
- **A new password or SSH key applies at once on a running Linux server**, through its guest agent, as on Windows.
  Without an agent that answers, it still applies at the next restart.
- **One password rule for servers.** Creating, rebuilding and changing a password all ask for 8 characters with an
  uppercase letter, a lowercase letter, a number and a symbol. Any symbol on a US keyboard works.
- **A new email address has to be confirmed.** The old one stays until the link sent to the new one is opened, and gets
  a notice then. A panel that can't send mail asks for the address twice.
- **A running backup can't be deleted**, as Proxmox would go on with it. The API answers 409 with `backup_in_progress`.
  Deleting its server stops the backup first. Deleted backups count toward the limit on how often a server can be backed
  up.
- **`convoy up` and `convoy restart` say how it went.** They wait until the panel answers, then print its URL, or why it
  didn't start or has no certificate. When `CONVOY_VERSION` was changed, `convoy up` says to run `convoy upgrade`, which
  makes a backup first.
- **`convoy upgrade` checks for 1 GB of free disk space** before it stops anything, refuses an older release, and names
  an image that doesn't exist. Once the new release runs, it deletes the images of releases older than the previous one.
- **Other `convoy` commands.** `convoy ps` fits a terminal and lists stopped services. `convoy logs web --errors` prints
  only the errors, and they stay in the log for longer. `convoy help <command>` explains each command. With your own
  database, `convoy backup` saves the panel's key and says the database isn't in it. `convoy artisan users:create` holds
  passwords to the panel's rules and makes one up when you leave it out.
- **"Committed" is now "Allocated"**, for storage and memory. The storage lists say when more is allocated than the
  storage holds, such as "2.2× its size". The Used bar turns yellow at 85% and red at 95%.
- **Enrolling a node or relay again no longer disconnects it.** The old secret works until Anchor has checked in with
  the new one. An Add node command refuses a host that is a node already, and says how to enroll it again.
- **A new address block has its addresses right away.** Generate addresses is only needed for blocks added before. A
  block can't overlap another one on the same nodes, but private ranges may repeat on a different bridge or VLAN. A node
  can be detached from a pool while its servers use it, and they keep their addresses.
- **A mounted ISO is ejected before a migration.** It kept the server off on its new node or had Proxmox refuse the
  migration. The dialog says so.
- **An extra disk gets the system disk's settings.** Space freed in it goes back to the storage, and it is qcow2 on
  directory and NFS storages. Existing disks stay as they are.
- **Bandwidth starts over at the time its month ends**, also after the panel was down that day.
- **Operating systems that can't be installed aren't offered.** One that needs a bigger disk is listed with the size it
  needs.
- **A VM without a network card can be imported** once its addresses are removed. The list says how many containers
  there are, which Convoy doesn't import.
- **Schedules show when they run in your own time.** They still run in UTC, which is shown next to it.
- **A phone's server page starts with the address and three large buttons**: Console, Restart and Shut down, or Restart,
  Shut down and Suspend for staff.
- **A confirmation stays open until the action is done**, and shows the reason if it fails. A half-filled form asks
  before it closes, and so does leaving New server or a preset. The steps of New server are pages, so Back goes to the
  previous step.
- **The servers list keeps itself up to date**, every 5 seconds while a server is being built, migrated, restored or
  deleted, and every 30 seconds otherwise.
- **Pages change faster and stay in place.** They fade in 0.15 seconds instead of sliding, and a thin line at the top
  shows that a slow one is coming. Back returns to where the list was scrolled. Graphs stay while another range loads.
- **Lists sort names the way people read them**: `web-2` before `web-10`.
- **Some things have a new name.** FQDN is Address, which takes an IP address or a name and is checked when you save it.
  "Load balancer" on a node's Storages page is Backup order, "Kill" is "Force off", and address pools are pools
  everywhere. The Bandwidth graph is Network and shows the current speed. The admin area says "customer" where it also
  said "client". The API keeps its names for these.
- **Storage lists a mounted ISO with the server's drives**, with Eject in its row, and drives have readable names such
  as "Disk (8 GiB)". Specifications list every disk, and the API returns `disk_sizes` on a single server.
- **Numbers on the dashboard open their lists**, and Delete moved from a node's page to the end of its Settings. The
  servers list and the API filter by `ready`, `waiting`, `installing`, `restoring`, `migrating` and `deleting` as well.
  Storages on the same disk count once.
- **Smaller changes.** Notices are one line with an amber dot instead of a yellow box. Copying a value shows a tick
  instead of a message. Form errors are short, such as `Required`. Save changes is off until something has changed.
  Buttons, links and fields are easier to tap. Sizes on the storage forms are in GiB. An admin without servers lands in
  the admin console after signing in. Changing a user over the API takes only the fields that change. A backup's
  `progress` is null once it has ended.

### Removed

- **The font that emails loaded from Google.** They use the reader's own fonts.
- **API addresses without a version, camelCase names and ISO uploads in one request.** See the breaking changes above.

### Fixed

- **Looking up an external ID with a comma in it returned another customer's server or account.**
  `filter[external_id]=a,b` was read as a list, so it found the record of `b`. External IDs, email addresses and names
  are taken as they're sent now. To look up several, repeat `filter[external_id][]=`.
- **The backup order of a node's storages wasn't used.** It was saved, but backups went to whichever storage came first
  in the database. A storage that's off in Proxmox, can't be reached, or has no room for a backup like the server's last
  one is skipped.
- **Uploaded ISOs and images never reached a node** on an install with Docker. The node got the panel's page instead of
  the file, and the mount or the build failed with "checksum mismatch". When a download fails now, the error says what
  the node got.
- **A restore could end as if nothing had happened while Proxmox still overwrote the server**, when the node answered
  too late or the panel lost its queue. The server could then start with the backup's addresses and plan. Convoy now
  asks the node whether the restore started and keeps the server closed until it says so. Lost restores are picked up
  again within five minutes, and one that's given up after a day leaves the server flagged.
- **A node that left its cluster lost its shared storages**, and their servers and backups with them.
- **Importing a VM cut off its traffic.** Turning on its Proxmox firewall put the default Drop policy into effect.
- **New servers could get an address that a VM outside Convoy uses**, for example one made after the backup a panel was
  restored from.
- **Backups that take over six hours were marked as failed** while Proxmox was still making them, and later their record
  was deleted but not their file. Updating puts such backups right.
- **Backup schedules at the limit.** One that keeps a single backup deleted it before the new one existed. The old one
  now goes after the new one has succeeded, so the server is one over its limit until then. A run also failed when
  deleting the oldest backup took over 15 seconds.
- **"Backup deleted" when Proxmox had refused**, for a protected backup or a file it can't delete. Convoy now waits for
  the answer, shows the reason and keeps the backup.
- **A backup to a storage that can't be reached said "Timed out".** It now says so and names the storage for
  administrators. The API's error code is `storage_unreachable`.
- **A migration or backup whose background job was lost blocked the server for a day.** The migration is undone after 15
  minutes. The backup is followed again within 5, and no longer ends as failed when its archive is good.
- **A migration cut off during the export left the server down and locked**, for example when the node ran out of
  memory. The VM is now unlocked and the export made again. If the migration still fails, the server ends up as it was
  before. This works with older Anchor versions too, unless a backup has also locked another VM on the node. The server
  then runs again, and its page says how to unlock it.
- **A migration that stopped after the old VM was deleted ended as failed**, with the server still pointing at the old
  node. It's now finished on the new one. While that node doesn't answer, Convoy keeps trying for an hour. After that,
  the server's page says what is missing and has Try again. In the API: `POST /servers/{server}/migration/resume`, and
  `is_resumable` on a deployment. The same goes for a migration inside a cluster.
- **A server could start with the network of the node it was migrated from** when a migration stopped before its new
  bridge and addresses were written. It now stays off until they are, also after Dismiss or when its node restarts.
  Start and Unsuspend say so, and the customer's page says to contact the provider. The API returns `is_network_pending`
  on a server, and refuses what would start it with `network_pending`.
- **A backup could be restored while a server's VM was on another node than the server**, after a migration that
  couldn't switch it over. That made a second VM on the old node and forgot the one with the data. It's refused now, and
  so is Dismiss, until the migration is finished. In the API: `is_switch_pending` on a server, and
  `migration_unfinished`.
- **Deleting a server left behind what a failed migration had put on another node**, its VM, a copy of it or the export,
  with the customer's disks. The deletion now removes those too. If that node doesn't answer, Convoy tries again for a
  day. After that the VM is counted on the node's page with the ones that aren't in Convoy. When the server's only VM is
  there, the dialog says so, and the deletion fails until the node answers. A VM there that is running may be in use, so
  it's never deleted: the deletion fails and says where it is.
- **The old VM could start with its node during a migration** and run beside the copy.
- **A full disk or a lost connection could leave the panel down.** Redis refused its own file after the disk had been
  full. `convoy up` now cuts out only the damaged bytes. An upgrade whose terminal closed left the worker and scheduler
  stopped. It now goes on, or starts them again, and what it did is in `backups/upgrade-<time>.log`.
- **The panel says why it's down.** With the database or Redis unreachable, every page was "500 Server Error". It now
  names the service and the commands to check it, and `/up` fails, so uptime monitors notice. It also says why it
  doesn't start when `DB_PASSWORD` was changed only in `.env`, or `APP_KEY` isn't the one the database was encrypted
  with.
- **A backup of the panel is complete or it isn't there.** Two at once could write to the same file, and a cut-off one
  kept its name. Only one command changes the install at a time, each dump is checked, and a missing panel key is an
  error.
- **A new server could go to the wrong owner.** Pressing Enter in the Owner field before the search had finished took
  the first user of the list before it.
- **A firewall policy that changed while a node was offline for more than a few minutes was never applied there.**
  Deleting a policy left its security group in Proxmox, and a migration left the old node's policies on the server.
- **An ejected ISO started again.** Ejecting only took effect at the next restart from the panel. It now empties the
  drive at once. The first mount of an ISO that the node was still downloading failed, one deleted from the library
  couldn't be ejected, and a link that answers with a web page was taken for an ISO.
- **The next power command was refused for a minute** unless somebody had the server's page open. It's now accepted as
  soon as the one before has ended.
- **Lists and the API showed an old power state for up to a minute** after a power command, an install, a restore, a
  suspension or a migration. A server showed as running during a backup although it was off, and servers on a node that
  doesn't answer said Running. Their `power_state` is null now.
- **Installs, rebuilds and deletions** ended as failed when the node was away for a few seconds, and now wait up to 15
  minutes. One whose jobs were lost never ended, a second install could be started while the first was running, and a
  deletion that Proxmox refused kept trying for hours. Deleting a server no longer fails because of an offline storage
  it doesn't use.
- **Problems on a node were reported as a 500.** A server that is busy or has no virtual machine is a 409 now, a node
  that can't be reached a 503, and anything else Proxmox refuses a 502. Values that a concurrent request took are a 422
  on their field.
- **A server could be started or changed while it was being installed**, by an administrator or an API token, and ended
  up without its network settings. Power commands, limits and the hostname are refused with `server_busy` until the
  install is done, and so is what would get in the way of a restore, a migration or a deletion.
- **The API's power commands `reset` and `resume` always failed**, because Proxmox refused one of their parameters.
  `suspend` was accepted during a backup and left the server paused after it. It's refused with `server_locked` then.
- **A paused server said Running.** Proxmox pauses a VM when its storage is full, and the API does with `suspend`. The
  server's page now says Paused and has Resume, and `GET /servers/{server}/state` returns `paused`. `shutdown` and
  `restart` are refused with `server_paused` until it's resumed. Resume says so when the server pauses again because
  the storage is still full. Lists can still say Running.
- **A rebuild over the API needed a password or SSH keys.** Without either, it keeps the keys the server has.
- **Build & limits accepted values the server can't start with**: more vCPUs than the node has, or less than 128 MiB of
  memory. A new speed limit or bandwidth quota took up to 10 minutes to apply.
- **Searching any list for a number, such as `109`, replaced the panel with an error page.**
- **A blank page after an upgrade.** From this release on, a tab that was open during an upgrade reloads once, at the
  page you clicked. A request for an old script gets a 404 instead of the panel's page, which browsers and proxies then
  cached for a year.
- **The sign-in page opened although you were signed in**, when the panel was restarting or a request was lost.
- **A console that was open while its server got suspended said Reconnecting.** It now says why it's closed, and opens
  again when that's over. One that was opened during a restart gave up, and waits for the server now.
- **A VM on a network made with Create NAT network couldn't be imported.** The page said that Proxmox didn't answer. It
  now shows the reason whenever a VM can't be read.
- **Importing a VM could take an address away from another server**, when two address blocks contain it and the one with
  that server was picked. It's refused now.
- **The installer finishes what it started.** Running it again after an interruption goes on with the same settings. It
  prints the administrator's password before it waits for the certificate, and says when the registry can't be reached.
  Ctrl-C while it installs Docker left a broken Docker. It now finishes that and stops then. With `--dir`, the commands
  it prints name the directory.
- **The API reference described many answers wrong.** Lists of objects, maps and 201 answers now match, and lists name
  their filters and sorts. API requests without an `Accept` header got a redirect for a validation error, and get JSON
  now.
- **The signing secret of the first webhook you added disappeared** before you could copy it. The webhook for a finished
  or failed install reported the server as still installing.
- **Why a node can't be reached** was explained wrong or not at all when Anchor wasn't running, a clock was wrong, a
  certificate had expired or Proxmox refused Anchor's API token. A node whose name stops resolving is reached at its
  last address. The connectivity check now fails the console paths that a proxy or the browser blocks.
- **Lists with many nodes or servers were slow**, with up to four queries for each row. The Storages page waited for
  every node and stayed empty when one storage hung.
- **Overview marked a private address as Primary**, though nobody can connect to it from the internet. It says Private
  now, and lists the public address and port of each port forward to copy.
- **Mail settings.** A failed test names the encryption to pick or what the mail server said, and picking an encryption
  fills in its usual port. Mail couldn't be turned off with the port left blank, and a changed password left a failed
  job on a panel without a mail server.
- **Firewall policies and rules took ports, addresses and protocols that Proxmox refuses.** The form now says which part
  is wrong, for customers too.
- **Smaller fixes for migrations.** One could overwrite a restore or rebuild that was started at the same moment. One
  inside a cluster was called failed after six hours while Proxmox was still copying, and can take a day now. A new
  server could get the VMID of a migration's copy. On Proxmox VE 9.3, a taken VMID ended a migration instead of the next
  one being tried. An Anchor that restarts while it copies no longer ends it. Whether the destination trusts the
  source's certificate is checked before the server is stopped. A refusal over a VLAN says so. The API took the node
  the server is already on, stopped the server and failed, and answers 422 now.
- **Smaller fixes for backups and storage.** A backup can be restored when the server's VM is gone from its node. A
  restore says that a backup is gone or its key is missing before the server is shut down. A backup that failed with a
  long message stayed at "In progress". API tokens get the reason why a backup failed. The quota on a schedule counted
  backups twice, and the storage menus showed too much free space.
- **Smaller fixes for lists.** Sorting servers by name did nothing but drop the newest-first order. The nodes list and a
  customer's server list had no set order, so a row could move between pages. A page past the end of a list shows the
  last page instead of nothing.
- **Smaller fixes for nodes and pools.** A node that enrolled again didn't get its port forwards back until one changed.
  The Relays page didn't count the nodes that use the default relay, which can't be deleted while they do. Moving a
  block's gateway left the new one free to hand out. A block's address map left an address held for a move out of its
  counts. A server that found no free address didn't say which pools were full. The dashboard counts addresses as IPAM
  does. Errors under `/api/anchor` were an HTML page, so `anchor enroll` couldn't print them. For a node that doesn't
  answer, the Import page and a refused migration showed the raw connection error.
- **Smaller fixes for servers.** Unsuspending an account started a server that was being migrated, and the VM that a
  failed install or deletion had left. When no node has room for a new server, the error says what each one lacks.
  Deleting a server during its first install could leave a VM on the node. An administrator couldn't change the hostname
  of a server without an operating system. An error from Proxmox about a setting now says which one. People who may not
  reinstall saw the install form. An administrator whose role can only view servers didn't see their graphs. A backup
  schedule changed with only a `time` in the API answered 200 and did nothing, and is refused now.
- **Smaller fixes for forms.** The first match in a picker wasn't selected when results came in after the last key, so
  Enter did nothing. Buttons were cut off on tablets and narrow phones, most of all in German. When the panel refused a
  new server, the reason was in a message that went away. A preset could be saved with a limit switched on and no number
  in it. The identity check offered a passkey to accounts that have none. A phone's keyboard covered the lower fields of
  a sheet. Checkboxes in a sheet didn't react to a mouse in a narrow window. Errors in a new image version weren't shown
  next to their field, and importing one image blocked the others. The ISO form said nothing when a link couldn't be
  checked, and gives the reason now, such as an address that isn't public.
- **Smaller fixes for the look.** The dark theme no longer opens with a white flash. Dialogs and pages don't jump while
  their content loads. A long name or many tags don't push the other columns out of a list. Long titles in Needs
  attention, names above graphs and the reason a node isn't listed in Import servers are no longer cut off. An ISO of
  unknown size doesn't say "0 B". Each tab of a server, node or user has its own title. Numbers and sizes are written
  the way the chosen language does it, and a few texts that were still English are translated. Row menus, checkboxes and
  graphs have names for screen readers.
- **Documentation.** The docs now cover moving the panel to another domain, what to do after restoring a backup, nodes
  that only have an IPv6 address, and how to free a server whose background job was lost. `BACKUP_PRUNE_AGE` is in
  minutes, not days.

## v6.0.0-alpha.8

Fixes what a second round of testing on real nodes found, in sign-in and API security, migrations, backup restores,
clusters and the installer. The panel now comes in German, Spanish and Chinese, and admins can set firewall rules that
customers can't remove. It's still an alpha: keep production panels on 5.x.

```bash
curl -fsSL https://install.convoypanel.com/6 | sudo bash
```

To move an earlier alpha install to this release, run `convoy upgrade`. If `/opt/convoy/.env` sets `CONVOY_VERSION` to
a single release, such as `6.0.0-alpha.7`, set it to `6` first. Before you upgrade:

- If webhooks or ISO links go to a private network, list it in `OUTBOUND_ALLOWED_HOSTS` in `.env`.
- If you use the admin API to reserve addresses or read a block's map, read the breaking change under Changed.

Then update Anchor on each node with `apt update && apt install --only-upgrade anchor`. Enrolled nodes keep working
without it, but closing open consoles and refusing port forwards the node can't use need Anchor v0.1.0-alpha.6. The
bundled relay moves to it with the upgrade.

### Security

- **A session opened with an `Authorization: Bearer` header wasn't recorded.** It never appeared under Sessions and
  survived every sign-out. Every session is recorded now, and revoking one also ends the "remember me" sign-ins that
  could open it again. Revoking a single session does that for all of the account's devices: they stay signed in until
  their session ends, then ask for the password.
- **An authenticator code worked for 15 minutes before and after its time.** It's now accepted for 30 seconds either
  side, and only once.
- **Signing in with OAuth or OIDC skipped the account's second factor.** An account that has an authenticator or a
  passkey is now asked for it after the provider signs it in.
- **Webhooks and ISO links could reach the panel's own networks.** Convoy refuses a URL that leads to a loopback,
  private, link-local, Tailscale or cloud metadata address. A webhook is checked again at every delivery and connects
  to the address that was checked, and its redirects aren't followed. **If your billing system or ISO mirror is on a
  private network, list it in `OUTBOUND_ALLOWED_HOSTS` before you upgrade**, or webhooks to it stop. See
  [docs/configuration.md](docs/configuration.md#private-destinations-for-webhooks-and-iso-links).
- **An application token kept working after its creator was suspended or demoted.** It's now refused with
  `token_creator_blocked` until that admin can manage tokens again. Tokens whose creator already lost that access stop
  working when you upgrade, and the API tokens page marks them Blocked. Tokens created with the CLI aren't affected.
- **API tokens could be created, changed and revoked without confirming your identity.** The panel now asks first, as
  it does for an account's own API keys.
- **An empty `abilities` list gave a token full access.** It's refused now, for application tokens and API keys. Leave
  `abilities` out for full access.
- **`0.0.0.0/0` and `::/0` counted as an IP allowlist.** They took the rate limit off a token without restricting it.
  They're refused now, and a saved token that has one is rate limited.
- **API keys survived a password reset.** A reset by email, by an admin or through a new invite now deletes the
  account's API keys and signs it out everywhere. Changing your own password still keeps them.
- **The bundled relay's token worked from the internet.** `CONVOY_RELAY_TOKEN` is now accepted only inside the panel's
  Docker network.
- **The mail test could send the saved SMTP password to another host.** Changing the host now needs the password
  again, for a test and for a save.
- **Deleting an ISO could delete another file.** An ISO added over the API could name any hosted file, such as an
  image's disk, and deleting the ISO deleted it. The path now has to come from an ISO upload, and the file stays while
  another ISO uses it.
- **Customers could see the node behind their server.** The client API returned the node's address, capacity and agent
  details. It leaves `node` out now, except for staff.
- **A staff member's name appeared in customers' activity once they lost their role.** It stays "Staff" now, also
  after the account is deleted. Actions of people who had already lost their role before the upgrade still show their
  name.
- Confirming your identity and changing your password allow 10 tries a minute, and sharing a server 5 a minute and 30
  an hour. Only a full administrator can delete a role. An SSH key has to be a single line.
- PHP and JavaScript dependencies are updated with their security fixes, phpseclib and Vite among them.

### Added

- **German, Spanish, Simplified Chinese and Traditional Chinese.** The panel, its error messages and its emails come in
  all four, besides English. Each person picks a language on their profile; before that, and before sign-in, the
  panel uses the browser's language, then `APP_LOCALE`. The client API takes the choice as
  `PATCH /api/client/account/locale`. Requests with an API token are always answered in English, and what queued jobs
  store, such as why a backup failed, stays in English. With `APP_DEBUG` on, the profile page also offers a
  pseudo-locale that marks text that isn't translated.
- **Firewall policies.** Admins can put firewall rules on servers that customers can't edit, move or delete, such as
  one that blocks outbound mail. A policy covers every node or the nodes with its tags, existing servers included, and
  can exempt servers. Customers see its rules locked on their firewall page, with your note, and can turn the policy
  off if you allow it. "Backup policies" is now "Policies", with a tab for each kind. The API has them at
  `/api/admin/firewall-policies`. Proxmox ignores the rules while a cluster's datacenter firewall is off, and the page
  says so.
- **Attach a provisioner to images from its own page.** The Images count on the Provisioners page opens a list of
  every image to pick from. The Add image form has the provisioner field too, and each image shows how many it runs.
- **Delete a node that still has servers.** For a node that is gone, such as one whose Proxmox was reinstalled, the
  delete dialog now offers to delete the node with its servers. Convoy doesn't contact the node: the servers are
  removed from Convoy as a deletion without a purge removes one, their IP addresses go back to their pools, and each
  one is audited and sent to webhooks as a server deletion. The dialog lists what can end up out of sync and asks
  for the node's name. The admin API takes it as `force` on `DELETE /api/admin/nodes/{node}`. It's refused while a
  server is migrating to or from the node.
- **Move an IP block to another pool.** A block's menu in IPAM has "Move to pool". Its addresses move with it and stay
  assigned, and the servers using them get their network settings synced again. The move is refused when a server
  using the block is on a network the new pool isn't attached to, and for the block of a NAT network's pool. The admin
  API takes it as `POST /api/admin/address-block-groups/{group}/address-blocks/{block}/move` with
  `address_block_group_id`. ([#295](https://github.com/ConvoyPanel/panel/issues/295))
- **How to install Anchor on a node.** Add node and a node's Settings page now show the commands that install or
  update Anchor above the enrollment command, with a link to the docs. `docs/deployment.md` has a new section, Install
  Anchor on a node.
- **The panel names the account a password goes to.** The password fields on a new server, on Rebuild and on the
  Security page said "root password", but cloud-init gives it to the image's login user, such as `ubuntu` or `debian`.
  They now name that account. `GET /servers/{server}/settings/auth` returns it as `username`, or null when the image
  leaves it to its distribution.
- **A running migration shows its steps.** The admin's server page lists the steps with their progress and time while
  a server is migrating, and moves on when it's done. The owner sees a progress screen instead of a server that looks
  fine while every action on it is refused.
- A locked backup can be unlocked from its menu, and an unlocked one locked. It takes the permission to delete
  backups.
- **Reserve IPv6 addresses.** An address in a block that creates its addresses on demand, as every IPv6 `/64` does,
  could only be reserved after it had been used. Any address in a block can now be reserved, by itself or as a range,
  with a note. The admin API takes it as
  `POST /api/admin/address-block-groups/{group}/address-blocks/{block}/addresses/reserve` with `addresses`, a list of
  addresses and `first-last` ranges, and an optional `note`.
- **Assign an address by typing it.** Assign address takes any free address in the block, and starts on the lowest one.
  The admin API takes it as `POST .../addresses/assign` with `address` and `server_id`.
- **An address map for blocks of any size.** IPv6 blocks and IPv4 blocks larger than a `/20` had no map. They are now
  shown 256 addresses at a time, and a search box goes to an address, a range, a server or a note.

### Changed

- **Emails match the panel's new design.** They now use the sign-in page's layout, colors and button, in light and
  dark. The email sent after a password change also links to the password reset page, when the account can use it.
- **Restoring a backup brings back only its data.** Proxmox also restores the backup's CPU, memory, network and
  firewall, which left the server different from what the panel shows, and could give it an address another server has
  now. The panel now applies the server's current plan, network and firewall rules again after the restore. Disks
  added after the backup are kept, disks deleted since come back and are listed again, and a disk that was resized
  since is grown back to its current size. A newer disk moves to the next free slot when the backup has a different
  disk in its slot.
- **A restore that won't work is refused before it touches the server**: when the disks wouldn't fit on the node's
  storage, when the backup needs a storage the node doesn't have, and when the backup's file was left on the node the
  server moved from. That last one was a server error.
- **A server can't be started while a backup is being restored onto it.** The start was accepted, and Proxmox could
  have run it with the backup's network.
- **The backup storage limit is enforced.** It was shown and never checked. A backup is refused once the server's
  backups use up the limit. A backup's size isn't known in advance, so the last one can go over it.
- **An open console closes when the access behind it ends**: on sign-out, when a session is revoked, when an account
  is suspended or deleted or its password is reset, when a server is suspended or changes owner, and when someone the
  server is shared with loses it. It used to stay open for up to 12 hours. Needs Anchor v0.1.0-alpha.6 on the node.
- **A port forward the node can't use says so.** Anchor now refuses ports the node itself needs, and the forward is
  shown as not working instead of looking fine. Forwards also answer only on the bridge's public address when it is an
  IP address the node has. Needs Anchor v0.1.0-alpha.6.
- **A server that's suspended stays off.** The panel stops a suspended server again whenever a check of its node finds
  it running, so a backup, an install or a start in Proxmox no longer brings it back. A server that finishes
  installing while it's suspended starts when the suspension is lifted. The API refuses to start or restart a
  suspended server with `server_suspended`.
- **Unsuspending no longer starts a server that was off.** The panel remembers whether the server was running when it
  was suspended, and starts it again only then.
- **Changing a server's SSH keys returns `200` with `isRemovedFromGuest` instead of `204`.** It's true when a removed
  key is gone from the running server, false when it still works there, and null when no key was removed.
- **A rebuild keeps the server's SSH keys and nameservers.** Both were dropped. Leaving `ssh_keys` out of the API call
  keeps the server's keys, and an empty list clears them.
- **Port forwards no longer show customers a private or Tailscale address.** When the panel reaches the node at one,
  customers see only the port until an admin fills in the network's public address.
- **Sessions last two weeks without activity instead of a year.** Set `SESSION_LIFETIME`, in minutes, for another
  limit. Installs made before this already have `SESSION_LIFETIME=525600`, a year, in `.env` and keep it. Change it to
  `20160` for the new default.
- **Checking an ISO link is a `POST` and needs `isos.manage`.** `/isos/query-remote-file` was a `GET` that any admin
  with `isos.read` could use to make a node fetch a URL.
- **The build settings endpoint takes only what changes.** `PATCH /api/admin/servers/{server}/settings/build` no
  longer requires the vCPU, memory, disk, backup and bandwidth limits. What a request leaves out keeps its value.
- **An unreachable node has its own error code.** A request about a server whose node doesn't answer gets a 503 with
  the code `node_unreachable` instead of a 500. Servers in the API have `isNodeUnreachable`, from the last node check.
- **A server can't be deleted, started, stopped or unsuspended while it's being migrated.** Deleting one left its
  migration running and its reserved addresses taken. The API answers these with a 409.
- **A migration that needs new addresses needs Anchor on the destination node to write cloud-init snippets, and a
  storage there with the Snippets content type.** Without them the server's password and SSH host keys would be reset,
  so the destination is refused and says why. Windows servers don't need either.
- **The client API reports a server as `ready` after a failed migration.** The admin API still reports
  `migration_failed`, until an admin dismisses it with `DELETE /api/admin/servers/{server}/migration/failure` or the
  new Dismiss button.
- **In a cluster, a local storage has its limits per node.** Its reserve, overallocation and automatic placement are
  saved for the node they're edited on. A shared storage still has one set.
- **The installer checks its answers.** It refuses a URL, a port, a path or a broken address as the hostname, and an
  address that isn't an email, before it installs anything, and asks again when there's a terminal. When the first
  administrator can't be created, it shows the reason.
- **The installer says when the panel has no certificate yet.** For a domain, it waits up to a minute for one. If none
  comes, it says that the URL doesn't open yet, what the domain resolves to and what to fix, instead of reporting a
  finished install.
- **`convoy upgrade` says what it waits for before a new major.** It lists the queued jobs by name each minute, and
  when it gives up it adds the command that deletes them.
- **Documentation.** The deployment guide now covers restoring a backup, on the same machine and on a new one, putting
  your own proxy in front, moving to an external database, and a firewall for port 2115 and for what guests can reach
  on their node. The configuration reference says that SMTP is set in Settings → Mail and that `MAIL_*` is read only
  once.
- When a backup is restored but the settings can't be applied, the restore is shown as not finished. The panel retries
  for about 15 minutes. After that the server is flagged under **Needs attention** and can't be started until an
  administrator chooses **Apply settings again**.
- Clearing a server's nameservers sets its IP pool's or node's again, instead of leaving it with the node's own
  resolvers. A server takes at most three.
- **Dark mode has more contrast**, in surfaces, faint text, outlines and switches.
  ([#292](https://github.com/ConvoyPanel/panel/issues/292))
- An IP pool's blocks sort by block, name, units and use, and tables show which columns can be sorted.
- **Breaking: the address API.** `POST .../addresses/{address}/reserve` and the `reserve` action of
  `POST .../addresses/bulk` are gone: use `POST .../addresses/reserve`. `GET .../addresses/map` no longer returns
  `sparse`, `tooLarge`, `totalUnits` or a unit's `index`. It returns `window`, `nextFree` and `match`, and takes `at`
  and `find`.

### Fixed

- **A block that hands out `/64`s couldn't create addresses.** One larger than a `/48` failed when a server needed an
  address from it, and a smaller one failed to show its map.
- **An address typed for a server got the wrong prefix.** In a block that creates its addresses on demand,
  it was saved as a `/128`, so the server couldn't reach its gateway. It now gets the block's prefix.
- **The test email said it used saved settings.** A test uses the settings in the form, saved or not.
- **Some form errors only read "Invalid input".** Production builds dropped the validation library's English messages,
  so a field without a message of its own, such as the email on the sign-in page, said nothing about what was wrong.
- **Counts of one read "1 units" or "All 1 backup slots".** They now use the singular.
- **A node that a server had migrated away from couldn't be deleted.** The finished migration still named the node,
  and the database refused to let it go. Deleting a node now drops the migration history that names it.
- **A server couldn't be removed from Convoy while a backup was unfinished.** Deleting a server with "no purge" was
  refused while any of its backups hadn't finished, even though that option leaves every file on the node anyway. On
  a node that was reinstalled or lost, a backup that was running never finishes, so its server, and so the node,
  couldn't be deleted until the panel marked the backup failed hours later. A deletion without a purge now goes ahead;
  one that purges the backups still waits.
- **Root couldn't log in to a Linux server with its password.** Images from the image catalog set `ciuser: root`,
  but the import dropped it. Cloud-init then gave the password and SSH keys to the distro's default user (`debian`,
  `ubuntu`, ...), and `root` had no password, over SSH or the console. The import now keeps it, and an image's
  hardware profile can set `ciuser`. Images imported before this keep the old profile: delete them and import them
  again from the image catalog, then rebuild any server whose root login fails. Deleting an image also deletes the
  provisioners on it, so note them first and add them again. ([#297](https://github.com/ConvoyPanel/panel/issues/297))
- **A new server could come up without its IP address.** The panel sent several changes to the VM at once and never
  read whether Proxmox took them, so one could be lost without an error. It now waits for each change, and a build
  fails with Proxmox's reason when one is refused.
- **Build & limits said it was saved when Proxmox refused the change.** Nothing is saved now, and the message says
  why. Limits only the panel reads, such as bandwidth and backups, still save while the node is offline.
- **A failed image download sat at 100% for three hours.** The build now fails right away with the reason Proxmox
  gives.
- **A slow create could leave a second VM on the node.** When Proxmox took longer than the request to create a VM, the
  panel built it again under another VMID. It now recognizes its own VM and waits for it.
- **SSH keys and nameservers always read as empty, so saving one replaced the rest.** Both cards now show what the
  server has.
- **An SSH key removed in the panel kept working on the server.** The panel now takes it out of the running server
  through the guest agent. When it can't, it says the key still works and where to remove it.
- **Bandwidth missed a minute in every sync.** A minute Proxmox recorded just after a sync was never counted. Traffic
  of an earlier VM with the same VMID isn't counted either.
- **Creating a server didn't count the memory its node had already given out.** It does now. On a node that's over its
  limit, Build & limits saves again as long as the server's memory doesn't go up.
- **Adding a disk to a server with no VM failed but still added the disk.** The disk is saved and created with the
  server's next build. When Proxmox refuses a disk, the panel no longer keeps a record of it.
- **Changing one disk while another was moving could lose the change.** The panel now asks you to wait until the move
  finishes.
- **Start, stop and restart said nothing when Proxmox refused them.** They now show why, such as a backup holding the
  server.
- **A suspended account was told its password was wrong.** With the right password, the sign-in page now says the
  account is suspended.
- **RSA keys of 3072 bits and up were refused.** That includes the RSA key `ssh-keygen` makes by default.
- **Changing your password could end in a server error.** The page showed `Route [login] not defined` and signed you
  out.
- **Values of the wrong type returned a server error.** Creating or changing servers, presets, webhooks, ISOs, API
  keys, boot order, firewall rules and rebuilds now answer 422 and name the field. A firewall rule that Proxmox
  refuses shows Proxmox's reason on the field.
- **`per_page=-1` returned the whole table.** A page has at least one item.
- **A server page opened by its short ID stayed on the install, restore or failed screen until it was reloaded.** The
  screen polled the server under its full ID while the page read it under the short one. Both now share one copy.
- **An open server page didn't notice a suspension or a deletion.** It now moves to the suspended screen, or says that
  the server wasn't found, within 10 seconds.
- **The firewall page showed "Accepted" when it couldn't read the rules.** It now says that the rules couldn't be
  loaded and offers to try again.
- **A server whose node can't be reached had blank pages.** They now say that the node can't be reached and what
  doesn't work until it's back, above what Convoy knows by itself.
- **Pages a shared account can't use said "check your connection".** Opened by a link, they now say that the account
  has no access, and headings with no pages under them are gone from the sidebar.
- **Two tabs open on a server's settings undid each other's changes.** Each save sent every field. General, hardware
  and limits now send only what was edited.
- **A pasted SSH key was lost when leaving the Security page before saving.** The page now asks first.
- **The `known_hosts` lines of a server behind port forwarding named its private address.** They now name the public
  address and port forwarded to port 22.
- **Prerelease panels were told that the last stable release was the newest.** 6.0.0-alpha.7 compared itself with
  5.0.2 and said it was up to date. A prerelease panel now checks prereleases too, a stable one still doesn't, and the
  highest version counts instead of the one published last.
- **The new server forms ignored parts of a preset.** The stepped form warns when the chosen node lacks the preset's
  tags, and the quick form no longer asks for an image and password when the preset leaves the OS to the owner. The
  storage list shows a storage's name when it has no display name.
- **Smaller fixes.** The port forwards table fits a phone. A node without any storage in Convoy, as after it leaves a
  cluster, says to add its storages instead of asking for a content type. A node that can't be deleted because of a
  running migration says so.
- **A migration kept retrying for hours when a node was out of reach.** The server was off the whole time and nothing
  said so. The panel now waits between attempts, stops at once when the node refuses, and gives up after 10 minutes
  without an answer. It records the reason, starts the server again on its old node, and lists it in Needs attention.
- **A failed migration locked the customer out of a server that worked.** The server stays usable and keeps its
  console, power and backups.
- **A migration that changed a server's addresses reset its password and SSH host keys.** cloud-init took the new
  addresses for a new machine. The server now keeps both. Windows servers aren't covered.
- **A migration said it completed when the server couldn't start.** It now fails with Proxmox's reason. A server on a
  VLAN is refused a node whose bridge doesn't carry that VLAN.
- **Port forwards kept their old public ports after a migration.** A port outside the new node's range, or one another
  server there uses, is now replaced with a free one.
- **Migrations ignored the destination storage's overallocation limit, and left the server's disks listed on the old
  storage.** The limit is checked before the migration starts, and the disks follow the server.
- **Addresses reserved by a migration that ended could stay taken.** They're released every hour, and a migration
  whose jobs are gone is ended.
- **Joining a cluster dropped a node's storage limits and could make its empty storage read as full.** A node keeps
  the limits its local storages had, and only its own servers count against them.
- **A node that left a cluster had to have all its storages added again.** Its local storages now go with it, with
  their limits and its servers' disks.
- **A node taken out of a cluster and put in a new one could show up in the old cluster.** It keeps the old cluster's
  certificate authority, which is all the panel compared. The panel now compares members too, and Confirm members
  separates two clusters that ended up as one. Migrations inside a cluster are blocked until its members are
  confirmed.
- **`sudo convoy` was "command not found" on AlmaLinux and Rocky Linux.** Neither sudo nor root's login shell looks in
  `/usr/local/bin` there. The installer now links `/usr/bin/convoy` to the command, and `convoy upgrade` adds the link
  to an existing install. Until then, run `sudo /usr/local/bin/convoy upgrade`.
- **`convoy upgrade --help` upgraded the panel.** `up`, `down`, `upgrade`, `backup` and `horizon` ignored their
  arguments. They now print help for `--help` and refuse anything else without doing anything. `convoy down -v` says
  how to delete the volumes.
- **`convoy up` reported success while another program held port 80 or 443.** After a reboot in which apache2 or nginx
  started first, the panel's container ran without ports and nothing could reach it. `convoy up` now fails and names
  the port and the program, and creates the container again once the port is free. `convoy upgrade` checks this before
  it stops anything.
- **An edited `compose.yml` kept the bundled relay on an old Anchor.** Every install with its own database has an
  edited file, and the relay's version is part of it. `convoy upgrade` now moves that version with each release and
  leaves the rest of the file alone. A relay image you chose yourself is kept.
- **Installing again after deleting `/opt/convoy` hung for five minutes and failed.** The old database volume was
  still there with a password nobody had. The installer now stops at once and prints how to erase or keep the old
  install.
- **The installer failed on a new server that was still upgrading its packages,** and said to install Docker by hand.
  It now waits up to 10 minutes for the other package manager.
- **The installer let Podman pass for Docker** and then failed halfway. It now refuses it before writing anything.
  When Docker has no Compose plugin, it names the package the system has: `docker-compose-v2` on Ubuntu,
  `docker-compose` on Debian 13.
- **A password with a `$` in `.env` lost part of its value.** Docker Compose reads `$name` as a variable. `convoy up`
  and `convoy upgrade` now name the setting and say to put it in single quotes.
- **The panel answered other names with a blank page over HTTP** when automatic HTTPS was off. It now redirects to
  HTTPS.
- **An install on an IPv6 address got an invalid panel URL** and a new certificate at every start. The address is now
  in brackets in `APP_URL`, and the certificate is kept.
- **The advice for a node Convoy can't reach pointed at the wrong setting.** For a node on a VPN such as Tailscale,
  `anchor enroll` now says to set the node's FQDN to its VPN address. The dialog for the agent address says that it's
  for a proxy with a public certificate.
- Several backups requested at the same moment no longer get past the backup limit or the throttle.
- A backup that failed before Proxmox wrote a file can be deleted.
- Creating a server and adding a disk refuse a storage from another node.
- A server with a one-word hostname no longer gets it twice, as in `web1.web1`.
- Adding a node with tags no longer sends the same change over and over.
- The panel says that a new hostname, password, SSH key or address needs a restart to reach the server, and that a new
  hostname, password or SSH key also gives it new SSH host keys.
- Memory in use is labeled as including the page cache, which is what Proxmox reports. Networks with NAT say they're
  IPv4 only, and a node with no nameservers says its servers copy its own.
- An application token on the client API gets a 403, and can upload images. An image upload stops at the size it was
  started with. An `Idempotency-Key` sent again with a different query string is refused.
- A NAT network Proxmox removed when its node joined a cluster is no longer offered for new servers or migrations.
- Changing a node's address to a name the panel can't resolve, such as a Tailscale one, is refused with a message.

## v6.0.0-alpha.7

Fixes address blocks on a panel upgraded from 5.x. It's still an alpha: keep production panels on 5.x.

```bash
curl -fsSL https://install.convoypanel.com/6 | sudo bash
```

To move an earlier alpha install to this release, run `convoy upgrade`. If `/opt/convoy/.env` sets `CONVOY_VERSION` to
a single release, such as `6.0.0-alpha.6`, set it to `6` first. The upgrade repairs the address blocks the 5.x
upgrade built, so a block may now show more units, or a pool more blocks, than before. The bundled relay stays on
Anchor v0.1.0-alpha.5.

### Fixed

- **Address blocks from 5.x couldn't be saved.** The upgrade made each 5.x pool hand out its whole subnet as one
  unit, so a /29 with several assigned addresses counted one unit, and its gateway sat inside that unit. Every save
  of the block failed, even one that only changed the description. It also put addresses from several subnets under
  one gateway, such as scattered /32s, in one block that covered only the first. The upgrade now makes one block per
  subnet that hands out single addresses, and installs already upgraded are repaired the same way. A migrated IPv6
  block now hands out new addresses from its whole subnet once the ones from 5.x run out.

## v6.0.0-alpha.6

Fixes enrolling nodes on a panel upgraded from 5.x. It's still an alpha: keep production panels on 5.x.

```bash
curl -fsSL https://install.convoypanel.com/6 | sudo bash
```

To move an earlier alpha install to this release, run `convoy upgrade`. If `/opt/convoy/.env` sets `CONVOY_VERSION` to
a single release, such as `6.0.0-alpha.5`, set it to `6` first. On a node from 5.x where enrollment failed, copy a new
command from the node's Settings page and run it again. The bundled relay moves to Anchor v0.1.0-alpha.5, whose
`anchor enroll` names the field it can't read in a reply from the panel. Nodes can stay on Anchor v0.1.0-alpha.4.

### Fixed

- **Nodes from 5.x couldn't enroll with Anchor.** The enrollment command on a node's Settings page gave a node with no
  agent yet no installation id, so `anchor enroll` stopped with `invalid type: null, expected a string`. The node gets
  one when it first enrolls.

## v6.0.0-alpha.5

Fixes what the alpha.4 test pass found. An admin with `users.manage` can no longer make or take over a Superadmin,
the panel checks the Proxmox firewall and turns it on once an admin approves, and migrations work for guests on LVM,
between members of a cluster and on Proxmox VE 9.3. The panel now has an identity key that Anchor pins, so an install
on an IP address can manage nodes and later move to a domain without enrolling them again. It's still an alpha: keep
production panels on 5.x.

```bash
curl -fsSL https://install.convoypanel.com/6 | sudo bash
```

To move an earlier alpha install to this release, set `CONVOY_VERSION=6` in `/opt/convoy/.env` and run
`convoy upgrade`. The `6` tag now follows the newest 6.x alpha or beta, so later ones arrive the same way. Enrolling a
node now needs Anchor v0.1.0-alpha.4 on it. Nodes already enrolled keep working, and once updated they pin the panel
key by themselves when a certificate authority issued the panel's certificate. On an install with a self-signed
certificate, run the `anchor pin-panel-key` command that `convoy panel-key` prints on each node. The upgrade turns off
"Trust this provider's email addresses" for every single sign-on provider. The panel now needs 4 GB of memory. The
bundled relay moves to Anchor v0.1.0-alpha.4.

### Security

- **An admin with `users.manage`, such as the built-in Billing role, could make a Superadmin or take one over.** It
  could create a Superadmin, give an account a role wider than its own, and change a Superadmin's password, email or
  second factor, then sign in as it. An application token with `users:write` could do the same. An admin without the
  Superadmin role now changes, suspends, deletes, invites or signs in as an account only when it holds every
  permission the account's role has, and assigns only such roles. The same goes for revoking an account's credentials
  and sessions. A token without full access is held to its abilities the same way: it holds a permission when it has
  the ability for every path the permission covers, `write` for a manage permission. It can't assign the Superadmin
  role or a role with `tokens.manage`, or act on a Superadmin, and it can't create or edit roles. Superadmins and
  tokens with full access aren't limited. The admin user pages hide the actions the API would refuse.
- **An invite signed in without the account's second factor.** For an account with an authenticator app or a
  passkey, accepting an invite now sets the password and then asks for the second factor, the way a password sign-in
  does. Adding a passkey through the invite is refused for such an account. A suspended account's invite is now
  refused before it sets the password or is used up.
- **`DELETE /users/{user}/passkeys/{passkey}` deleted a passkey belonging to another account.** It now answers 404
  unless the passkey belongs to `{user}`.
- **An identity provider could sign in to any account by asserting its email, admins included, with no password or
  second factor.** Match by email was on by default and covered every provider. Now an identity whose verified email
  matches an account it isn't linked to doesn't sign in. The login page says the email already has a Convoy account and
  asks for that account's password and second factor, or a passkey, and the identity is linked once that sign-in
  succeeds. It waits 10 minutes, and a sign-in to another account links nothing. Match by email is replaced by Trust
  this provider's email addresses on each provider in Settings → Single sign-on, which signs in on a verified email as
  before. **The upgrade turns it off for every provider**, whatever Match by email was set to: turn it on again for the
  providers you trust. On `PUT /settings/oauth`, `link_by_verified_email` is gone and each provider takes `trust_email`.
- **Connecting or disconnecting a single sign-on provider needed no identity confirmation.** A signed-in session alone
  could link an identity that then signs in without the password or second factor. Account → Security now asks for the
  password or a passkey before it connects or disconnects a provider, as it does for passkeys and API keys.
  `DELETE /api/client/account/oauth-connections/{id}` answers 403 without a confirmed identity. Connecting a provider
  is recorded in the audit log as `account.oauth-connection.created`.
- **Server firewalls did nothing on a default Proxmox install, and the panel didn't say so.** Proxmox enforces no
  guest firewall rule, policy or address filter while the datacenter firewall is off, as it is after install. The
  panel now checks every 15 minutes, and a node whose firewall is off gets a notice on its page and an entry in Needs
  attention. Turning it on is the admin's decision: Review lists what changes, and Turn on gives servers without a
  firewall policy the Accept policy their page shows, sets host firewalls nobody has configured off so SSH, the web
  interface and Anchor stay reachable, and then turns the datacenter firewall on. A customer's Firewall page says when
  its rules aren't enforced.
- **A server without a firewall policy was shown as accepting inbound traffic.** Proxmox's default inbound policy for
  a guest is DROP, so turning the datacenter firewall on cut off every server whose owner had never saved a policy,
  while its page said Accepted. New servers get an explicit Accept policy in both directions, and a missing policy is
  shown as Proxmox applies it.
- **A failed migration stored the token that downloads the guest's disk.** When the destination couldn't fetch the
  archive, Anchor's error quoted the archive's URL with its 6-hour token, and the panel kept it as the step's failure
  reason, where an admin or the failed-job log could read it. Failure messages now lose URL query strings, tokens,
  secrets and passwords before they're stored, and again before they're shown.
- **The panel's replies to Anchor weren't signed, and a heartbeat token could be sent twice.** Anchor checked only
  the TLS certificate of whatever answered at the panel's address. The panel now has an Ed25519 identity key, created
  on first start in `storage/anchor/identity.key`, and signs every response from `/api/anchor` with it, errors and
  throttling included, over the status, the body, the time and a nonce from the request. Enrollment commands pin the
  key with `--panel-key`, and Anchor 0.1.0-alpha.4 refuses a reply that the key didn't sign, that answers another
  request, or that is more than five minutes old. Enrolling needs that release: an older
  Anchor is refused before the token is spent, with "Update Anchor on this host. This panel needs Anchor
  0.1.0-alpha.4 or later." Nodes already enrolled keep working, and once updated, Anchor pins the key from a
  heartbeat reply when its connection to the panel is verified. The panel accepts each heartbeat token once: one
  whose `jti` it accepted in the last 3 minutes gets a 401, `This heartbeat token was already used.`

### Added

- **Migrate a server to another member of its cluster with Anchor.** When Anchor on both nodes can do it, the Migrate
  dialog lists a member twice: Proxmox migration and Anchor copy. The Anchor copy stops the server for the whole copy
  and gives it a new VMID, and it works when Proxmox refuses to migrate the guest. Proxmox migration stays the
  default. Also `transport` (`cluster` or `anchor`) on `POST /servers/{server}/migration`.
- **`convoy panel-key` and `convoy enrollment-command`.** `convoy panel-key` prints the panel key's fingerprint and the
  `anchor pin-panel-key` command for a host that is already enrolled. `rotate` starts moving every node and relay to a
  new key, which each takes on its next heartbeat, `retire` deletes the old key once all have, and `replace` makes a
  new key the old one doesn't vouch for, for a key that may have leaked. `convoy enrollment-command <node>` prints a
  node's enrollment command, `--relay <relay>` a relay's, and `--new <name>` a single-use command for a new node, good
  for 15 minutes. The installer prints the fingerprint at the end. On an install whose certificate no CA issued, the
  panel says to compare the key in an enrollment command with `convoy panel-key`.
- **The panel key on Settings → Anchor, and how each node trusts the panel.** Settings → Anchor shows the key's
  fingerprint, a rotation's progress and the nodes and relays with no key pinned. A node's page and the Relays page
  flag a certificate no CA vouches for ("Panel certificate not CA-verified"), certificate verification turned off in
  `anchor.toml`, and plain HTTP, and Needs attention lists them, the first as one entry for all nodes. A node or relay
  with no key pinned, or one the panel no longer holds, shows the `anchor pin-panel-key` command.
  `ANCHOR_VOUCHED_CERTIFICATES` lists certificates for a proxy of your own that no CA issued.

### Changed

- **The panel needs 4 GB of memory.** At the 2 GB the docs gave as the minimum, the host ran out of memory when the
  worker started its processes and stopped responding. The installer stops on a machine with less than 4 GB, unless
  `CONVOY_ALLOW_LOW_MEMORY=1` is set.
- **Anchor heartbeats can be signed instead of carrying the secret.** The panel accepts a heartbeat token signed with
  the installation's secret, for the `anchor.heartbeat` audience and the request's body, as current Anchor builds send.
  The `<uuid>.<secret>` bearer older builds send is still accepted.
- **The bundled relay runs Anchor 0.1.0-alpha.4 and pins the panel key.** It enrolls with `--panel-key first-use`
  over the stack's internal link, and a relay enrolled before pins the key at its next start. The panel needs Anchor
  0.1.0-alpha.4 on every node and relay it enrolls.
- **`convoy backup` saves the panel key next to the dump,** as `convoy-<time>.identity.key`, readable by root alone.
  A panel restored without it has to enroll every node and relay again. docs/deployment.md says how to put it back.

### Removed

- **An image's minimum vCPUs and memory.** The create form refused a plan below them, but one vCPU on a fast CPU can
  be enough. The image form no longer has the two fields, a catalog import no longer copies them, and the image
  endpoints no longer take `minimum_cores` and `minimum_memory`. The disk is still a minimum: a server's disk can't be
  smaller than its image's.
- **Create the virtual machine now.** The New server page and server presets no longer offer it. Turned off without
  letting the owner choose the OS, it made a server whose virtual machine was never built, and the install always
  failed. A new server is now either built from an image or left for its owner to choose an OS. To add a guest that
  already exists on a node, import it. `POST /servers` and preset settings ignore `should_create_vm`.

### Fixed

- **A single sign-on with Create accounts on and Match by email off failed with a 500 when its email belonged to an
  account.** It now asks for that account's sign-in to link the identity.
- **A failed restore was reported as done, and a backup taken before a rebuild couldn't be restored.** The panel set
  the server back to Ready without reading how the Proxmox task ended, so a restore that failed, even after it had
  replaced the disks, looked like one that worked, and the activity log said "restored a backup" from the moment it
  was asked for. A restore is now tracked like an install: the progress screen shows the restore, and one that fails
  says so with the reason on the server's Overview and Backups pages and on the admin server page, including that the
  server's disks may have been changed when Proxmox got that far. The activity log says the restore started, and a
  failed one gets its own entry, `server.backup.restore-failed`, which webhooks can subscribe to. Proxmox VE 9.3
  refused every backup taken before a rebuild, since the rebuild gives the guest a new identity; restores now pass
  `allow-identity-mismatch`, and leave it out on a Proxmox VE that doesn't know it.
- **A failed install, rebuild, deletion or migration didn't say why.** The customer's screen said "The node did not
  say why" while the reason was stored, admins saw it as raw JSON and only on the customer's page, and the admin
  server page showed nothing. A failed step now gives a plain reason for the causes seen in practice: the virtual
  machine or a volume missing on the node, a full storage, a locked server, a backup from another virtual machine, a
  node Convoy couldn't reach, or a timeout. Admins also see what Proxmox or Anchor said, without the JSON, and the
  admin server page shows the last deployment that failed, with the step. In the API, a step's `errorCode` is now the
  cause for every caller, with `errorReason` beside it, and `errorMessage` is still for staff.
- **The Rebuild confirm dialog said the server's firewall rules were kept.** A rebuild deletes the server's virtual
  machine, and Proxmox deletes its firewall rules and policies with it. The dialog and the Rebuild page now say
  they're removed. The rebuilt server gets the Accept policies a new server gets, which is what its Firewall page
  shows.
- **Migrating a running server cut its power.** The stop before the move was a hard stop, so the guest lost what it
  hadn't written to disk yet and its filesystems weren't unmounted. In testing, a 50 MiB file came out truncated. A
  migration now shuts the server down through ACPI or the guest agent, and Proxmox kills it only if it hasn't stopped
  after 2 minutes. A stop that Proxmox refuses, such as for a locked server, now fails the step with Proxmox's reason
  at once. Deleting and rebuilding a server still stop it hard, since its disks are deleted next.
- **A migration could delete the server from both nodes.** If the panel lost the source node just after asking it to
  delete its copy, the step failed half an hour later and the rollback deleted the verified copy on the destination
  too. Once the delete has been asked for, a migration now only goes forward. If the source doesn't confirm the delete
  within 10 minutes, the server moves to the destination anyway and is flagged with the node and VMID of the old copy
  for an admin to check. The flag clears once that node no longer has the VMID, and it doesn't hold up network changes
  or another migration.
- **A node that joined a cluster said the connection failed "for a reason Convoy does not recognize".** Joining
  replaces the node's API tokens with the cluster's, so Proxmox answers every call Anchor passes on with a 401. Any
  401 from Proxmox now gives the node a status of its own, `anchor_token_rejected` ("Proxmox no longer accepts
  Anchor's API token"), with the fix: run the enrollment command on the node again.
- **Proxmox VE 9.3 refused every cluster member as a migration destination.** Its migration check lists each member
  it accepts under `not_allowed_nodes` too, with an empty entry. The panel read that as a refusal. A node is now
  refused only when its entry gives a reason and Proxmox doesn't also list it as allowed.
- **An install on an IP address couldn't manage any node.** Its self-signed certificate was marked as a CA, named only
  `localhost` and changed with every new container, and Anchor refused it, so `anchor enroll` failed with
  `CaUsedAsEndEntity`. The panel now keeps a certificate for its address in the storage volume, and its key vouches
  for it: Anchor accepts a certificate whose fingerprint the panel signed. Each node shows "Panel certificate not
  CA-verified", and Needs attention has one entry for all of them. Moving the install to a domain later needs no
  re-enrollment. Needs Anchor 0.1.0-alpha.4.
- **Upgrading from 5.x left every request failing.** A 5.x `.env` names its cache `CACHE_DRIVER`, which Laravel 11
  stopped reading, so the panel fell back to a database cache with no table and answered every sign-in and API call
  with a 500. `convoy upgrade` now sets `CACHE_STORE` from `CACHE_DRIVER`, and on an install that is already
  upgraded it sets it and restarts the panel.
- **`CONVOY_VERSION=6`, as the 5.x upgrade steps say, pulled nothing.** The `6` image tag was published only for
  stable releases, and 6 has none yet, so `convoy upgrade` stopped with Docker's "not found". Until 6.0.0 is out, `6`
  now follows the newest 6.x alpha or beta, and the installer's default installs it. `latest` still goes only to a
  stable release.
- **A malformed Anchor bearer got a 500.** A heartbeat whose bearer named something other than a UUID failed with a
  database error instead of a 401.
- **A name could reverse the text printed after it.** A name holding U+202E, the right-to-left override, showed
  reversed in every list, and so did whatever came after it on the same line, such as the rest of an audit entry, a
  toast or an email. The panel now refuses U+202A to U+202E and U+2066 to U+2069 with a 422 in the names people type:
  servers and their hostnames, users, images and image groups, nodes and storages, presets, roles, IP pools, ISOs,
  backups, SSH keys, API tokens and the rest. Names already stored keep these characters. Lists, page titles, the audit
  and activity feeds, Needs attention, dialogs, toasts and emails now set each name apart from the text around it, so
  an override stays inside the name and a name in Arabic or Hebrew still reads right to left.

## v6.0.0-alpha.4

Adds single sign-on setup in the panel, user suspension, presets that place servers by node tag, storage and vCPU
overallocation, and moving a server's disk, bridge or VLAN, along with fixes for NAT networks, Windows servers and
phone layouts. It also takes December's Laravel, Guzzle and Symfony security releases. It's still an alpha: keep
production panels on 5.x.

```bash
curl -fsSL https://install.convoypanel.com/6 | sudo bash -s -- --version 6.0.0-alpha.4
```

To move an earlier alpha install to this release, set `CONVOY_VERSION=6.0.0-alpha.4` in `/opt/convoy/.env` and run
`convoy upgrade`. The upgrade copies the `OAUTH_*` settings into Settings → Single sign-on once; change them there
after that. Enrolling a node now needs Anchor v0.1.0-alpha.3 or later on it. Nodes already enrolled keep working on
v0.1.0-alpha.2. The bundled relay moves to Anchor v0.1.0-alpha.3.

### Added

- **Edit an ISO.** ISOs has Edit for the name, the file name and, for a linked ISO, its URL and SHA-256. Nodes keep
  the copy they have under the file name, so a new checksum needs a new file name and is refused without one.
- **Order image groups and images.** Each has a sort order; lower comes first and ties sort by name, so existing
  lists stay alphabetical. It applies to the admin lists, the create form and a customer's reinstall picker.
- **Edit an image's minimum vCPUs and memory.** The image form shows both. They were only set by a catalog import.
- **Name staff in customers' activity logs.** Settings → Accounts has Name staff. On, a customer sees which admin
  acted on their server; off, as before, they see Staff.
- **Set up single sign-on in the panel.** Settings → Single sign-on turns Google, GitHub, GitLab and OpenID Connect
  sign-in on and off, holds their client IDs and secrets, and shows the redirect URI for each. It also has the
  account matching and account creation switches. An upgrade copies what `OAUTH_*` set, once; after that the
  environment isn't read for these providers.
- **Port forwards on the Application API.** `GET`, `POST`, `PUT` and `DELETE /servers/{server}/port-forwards`, so a
  billing system can open ports for a server on a NAT network.
- **Move a server to another bridge or VLAN.** Build & limits has a Network card. Saving moves the server's NIC. The
  server's addresses have to come from pools on the new bridge and VLAN, or the save is refused.
- **Default nameservers for new servers.** A pool and a node can each set up to 3 nameservers. A server is built with
  those of the pool its first address comes from, or else its node's. With neither, Proxmox gives the guest the
  node's own resolvers, as before. Also `nameservers` on the pool and node update endpoints.
- **Move a server's disk to another storage on its node.** Disks has Move on every disk, the primary one included.
  Proxmox copies the disk while the server runs and removes the old volume once the copy has finished. The disk
  shows where it's going until then. A resize or a migration waits for the move. Also
  `POST /servers/{server}/disks/{disk}/move`.
- **Change a server's CPU type, start on boot and guest agent.** The admin server page's Build & limits has a
  Hardware card. A generic CPU type such as `x86-64-v2-AES` lets a server live-migrate between nodes with different
  CPUs. The CPU type and agent change when the server next starts from off. A rebuild keeps these settings. Also
  `GET` and `PATCH /servers/{server}/settings/hardware`.
- **Move the day a server's bandwidth quota resets.** Build & limits has Resets on day, so the quota can line up
  with a billing cycle. Also `bandwidth_reset_day` on `PATCH /servers/{server}/settings/build`.
- **Keep a pool to one VLAN on a bridge.** Attaching a pool to a VLAN-aware bridge can name a VLAN. A server on the
  bridge then gets addresses from that pool only when it is on that VLAN, by its own tag or the bridge's default. A
  pool attached without one serves every VLAN, as every pool did before. The pool's Nodes tab shows each bridge's
  VLAN, the address pickers list only what a server on its VLAN can take, and moving a server to a VLAN its
  addresses don't come from is refused. Also `vlan_tag` on `POST /address-block-groups/{group}/nodes`.
- **A note on a reserved address.** Reserve asks for an optional note, such as what the address is held for, and
  the address list shows it under the state. Add note or Edit note changes it later. Releasing or assigning the
  address clears it. Also `note` on `POST …/addresses/{address}/reserve` and `PATCH …/addresses/{address}`.
- **Detach a pool from one bridge.** Detach on a pool's Nodes tab now takes the pool off that bridge only. It used to
  take it off every bridge on the node. `DELETE /address-block-groups/{group}/nodes/{node}` takes
  `network_interface_id` for the same; without it, every bridge on the node is detached as before.
- **Stop new servers on a node.** A node's settings have Take new servers. Off, nothing is created on the node or
  migrated to it, by hand, by tags, by a preset or through the API. Its servers keep running, and guests already on it
  can still be imported. The node picker says when a node isn't taking servers.
- **Overallocation for storage.** A storage can cap the disk the panel hands out on it at its size plus a percentage.
  On thin storage a new disk takes almost nothing until it's written to, so free space alone never stops the panel
  promising more than the pool holds. Creates, resizes, added disks and automatic placement all keep to it. Unset
  means no limit, as before.
- **Overallocation for vCPUs.** A node can cap the vCPUs handed out across its servers at its threads plus a
  percentage. Unset means no limit, as before.
- **Keep a storage or a bridge out of automatic placement.** Off, the panel doesn't pick the storage or bridge for a
  new server on its own, such as a NAT network or a backup share. It can still be chosen by hand.
- **Suspend a user.** The user page has a Suspend button. A suspended account is signed out everywhere, can't sign in
  by password, passkey, OAuth, sign-in link or invite, and its API keys are refused. Every server it owns is suspended
  and stopped. Servers whose node doesn't answer are named in the result and keep running; suspending again retries
  them. Unsuspending lifts the account and the servers that were suspended with it, not ones suspended on their own.
  A suspended account can't be given a server. Also `POST /users/{user}/suspend` and `/unsuspend`.
- **See and sign out a user's sessions.** The Security tab on a user's page lists the browsers signed in to the
  account, each with a Sign out, and Sign out all, which also ends "remember me" sign-ins.
- **Create and edit server presets on the presets page.** New preset opens a form with every setting the New server
  form can take from a preset, and a preset's name opens the same form to change it. Its uuid stays the same, so
  integrations that create servers from it keep working. Save as preset is on every step of the New server page.
- **Presets can place servers by node tag.** A preset can name one node, any node, or nodes carrying every one of
  some tags. Applied in the New server form, the automatic pick keeps to those tags. Through the API, a create with
  the preset and no `node_id` goes to the emptiest node with the tags.
- **Choose a new server's IP addresses.** New server's network step has Automatic, which takes a count as before, and
  Manual, which lists the free addresses in the pools on the chosen network interface to tick. Typing a whole address
  and pressing Enter adds it, including an IPv6 address or one in a large IPv4 pool that hasn't been handed out yet,
  which the list can't show.
- **Change a server's IP addresses after it is created.** The admin server page has an IP addresses tab that adds free
  addresses from the pools on the server's network interface, the same way, removes them and picks which one is
  primary. Changes are written to the guest's firewall, cloud-init and NIC, and the guest picks up a new primary
  address when it restarts. Removing the primary address makes another of the same version primary.
- **Keep a node's cluster CA current.** Anchor reports the fingerprint of the node's cluster CA with each heartbeat.
  When it changes, the panel takes the new CA if Proxmox reports the same fingerprint over a connection the saved CA
  verifies. Otherwise it keeps the saved CA and shows both fingerprints on the node's page with an Approve button.
  Both are in the audit log. Anchor builds that don't report a fingerprint keep the CA they have.
- **Revoke all other sessions.** The Sessions card on the security page has a Revoke other sessions button. After a
  password or passkey check, it signs out every device but the one you're using, including any signed in with
  "remember me", and is recorded in the audit log with the number of sessions it ended.
- **See a server's SSH host key fingerprints.** The server's Security page has a Host keys card with the SHA256
  fingerprint of each ED25519, ECDSA and RSA host key, read from inside the guest through the QEMU guest agent, and a
  button that copies `known_hosts` lines for the server's addresses. The last keys read stay on the card while the
  server is off, and are cleared when it is rebuilt or restored from a backup. Every sub-user can see them.

### Changed

- **New servers start when their node boots.** Images left start on boot off, so after a node rebooted its servers
  stayed off. It's on by default now, and an image can still turn it off.
- **A NAT network's address pool belongs to it.** The pool can't be attached anywhere else, detached or deleted, and
  no other pool can be attached to the NAT network. Its block can be renamed, but its range and gateway can't change,
  and the pool takes no other block. IPAM shows which NAT network a pool belongs to. Deleting the NAT network deletes
  its pool. Pools made for NAT networks before this release are left as normal pools.
- **The node's Network page lists each bridge's IP ranges.** The table has a name, the IP ranges of the pools attached to
  the bridge, and a server count. VLAN-aware and NAT bridges say so after the name. The description, port forwarding
  range and allowed VLAN tags are in the Edit dialog.
- **A bridge's VLAN settings come from Proxmox.** For a bridge Proxmox lists, the panel reads whether it's VLAN-aware
  and which tags it allows (`bridge_vids`, 2–4094 when unset) when the node's Network page loads, and again before a
  VLAN is declared, a server is put on a VLAN or a tagged guest is imported. The VLAN-aware checkbox is only shown for a
  bridge Proxmox doesn't list, and the API refuses an `is_vlan_aware` that contradicts Proxmox. A tag outside the
  bridge's list can't be declared or given to a server. VLANs already outside it, or on a bridge that's no longer
  VLAN-aware, are marked Not allowed on the Network page. Reading Proxmox never clears a server's tag or a declared VLAN
  and never rewrites a guest's NIC.
- **The Sessions card shows at most five sessions.** This device comes first. Show all opens the full list in a sheet,
  where sessions can be revoked too.
- **Revoking a session asks for a password or passkey check first,** the same as revoking an API token.
- **Enrollment checks which address reaches the node before it replies.** `anchor enroll` answers on port 2115 while
  the panel tries the node's hostname, then the address the enrollment came from, and prints which one the panel kept,
  or each address and why it failed. A node no address reached is kept at the address the enrollment came from and
  shown as unreachable with those reasons, and the status check keeps trying it. A node used to be listed at its
  hostname until its agent first checked in, often a short name that nothing resolved. Re-keying a node checks the
  address it already has and leaves it as it is.
- **Enrollment needs an Anchor that answers the address check.** An older Anchor is refused, without using up the key
  or replacing the node's credentials, with a message to update Anchor and run the command again.
- **The image is built on serversideup/php v5.2.9** instead of v4.5.1, since v4 has no build with PHP's December
  fixes. It brings FrankenPHP 1.14.2 and Caddy 2.11.9, which have security fixes of their own. Requests with more
  than 16 KiB of headers now get a `431` error.

### Fixed

- **Profile pictures went out with a public `Cache-Control` header as well as the panel's private one,** so a proxy
  or CDN in front of the panel could cache them. The image's web server marks any address ending in `.webp` as
  public. Picture addresses no longer end in `.webp`.
- **Uploading a profile picture failed with a server error.** The container image didn't have PHP's GD extension,
  which crops and re-encodes the picture. It has GD now, and EXIF, so a portrait photo from a phone is stored upright.
- **Windows servers on a NAT network stayed on DHCP.** Addresses generated for a pool were saved as `/32` instead of
  the pool's prefix, and Windows refuses a `/32` whose gateway is off the subnet, so cloudbase-init left the adapter on
  DHCP. They now take the pool's prefix, and existing ones are corrected.
- **A new Windows server's password didn't work, and it was on DHCP, for the first few minutes.** cloudbase-init sets
  both a couple of minutes after the sign-in screen appears. The build now also sets the password and static addresses
  through the QEMU guest agent as soon as Windows setup finishes.
- **Opening an image group on the Images page showed the last group's images until the new ones loaded.** The sheet
  now shows a placeholder while it loads.
- **Creating or deleting a NAT network failed with "Not a HASH reference".** Proxmox calls that take no parameters
  went out with `[]` as their body, which Proxmox can't read. They now send `{}`. Snapshot rollback and the guest
  agent's ping, shutdown and fstrim sent the same body and are fixed too.
- **A new NAT network had no addresses to give servers.** Creating a server on it failed with "There are not enough
  available IP addresses". Its pool's block was made without generating its addresses. They're generated with the
  network now.
- **Test connection enabled Save on a node's settings page when the host matched the saved numbers.** Save and Discard
  now appear only when the host's sockets, cores, CPUs or memory differ from what's saved.
- **A preset's image wasn't filled in when the preset was applied.** The API returned it under the old template
  names, which the form doesn't read.
- **The primary disk couldn't be made larger from a server's settings page.** The check compared it with a node disk
  limit that no longer exists, so any growth was refused. It now checks the free space on the disk's storage, and a
  smaller size is refused, since a disk can't be shrunk. The disks list shows the new size.
- **Resetting a user's password from the admin area left them signed in.** It now signs the account out on every
  device, including "remember me", the way changing your own password does.
- **A node's Anchor identity and cluster CA could be changed through `PUT /nodes/{node}`.** Enrollment sets the
  identity and a changed CA goes through the review dialog. The update endpoint ignores both now.
- **`PATCH /servers/{server}` changed the panel's VMID and lifecycle for a server without touching the guest.** Both
  fields are ignored now.
- **Sending `address_ids` to `PATCH /servers/{server}/settings/build` failed with a server error.** It was checked
  against a table that doesn't exist.
- **A node with a long name couldn't save its settings.** The form allowed 50 characters and the API 191. Both allow
  191 now.
- **Re-enrolling a node that had no cluster CA didn't save the one Anchor sent.** It does now, unless the system trust
  store verifies the node's agent.
- **A server whose owner picks the operating system showed four empty cards instead of the images.** The image list
  was blocked for servers that aren't ready, after the route was renamed in the move from templates to images. The
  picker also shows an error with a retry button when the list fails to load, where it used to stay on placeholders.
- **The primary disk's interface showed as pending forever.** Nothing recorded which slot the system disk went into.
  The build records it now, and the disk list reads it from the guest once for servers built before.
- **A large IPv4 pool or an IPv6 pool could stop handing out addresses.** It took the address after the highest one
  it had stored, so an imported guest's address near the top made it skip everything below, or call itself full. It
  now takes the lowest free one. It also never hands out the broadcast address of a large IPv4 pool.
- **A reserved address could be picked for a new server.** The server was created without it. Creation now refuses it.
- **Removing a server's primary address left the guest configured with it.** The primary moves to another address the
  server still holds, or is cleared.
- **Turning TLS verification off for a node broke its consoles through a relay, and migrations from it.** The relay
  and the migration destination checked the node's certificate against public roots, which a Proxmox certificate
  never passes. They now get the node's cluster CA whether or not the panel verifies the node itself.
- **Swiping back or forward on a phone showed the page change twice.** iOS slides the other page in under the finger,
  then the panel put the page being left back on screen and ran its own transition from it. Back and forward on a touch
  screen, and any back or forward the browser animates itself, now go straight to the page.
- **iOS zoomed into the page when the search box at the top of a picker took focus,** such as the owner picker on New
  server. Its text was 14px; it is now 16px on phones, like the other fields.
- **A node's Network page pushed Create NAT network off the left edge of a phone screen.** The two buttons now wrap.
- **Saving an image the server refused looked like nothing happened.** The image form had nowhere to show an error on
  its hardware settings, so the fields grayed out, came back, and the form stayed open with no message. The error now
  shows under Hardware. A refusal on a field the form doesn't show, such as the minimum cores, shows a toast.
- **Form fields grayed out for a moment on every save,** which looked like an error when the save was fast. Fields now
  keep their look and can't be changed until the save finishes, and the save button shows that it's in progress.
  Saving an image also closes its form as soon as the server answers, and shows `Image updated`.
- **Images imported from the catalog couldn't be saved from the admin form.** Proxmox lists numbered settings once,
  as `serial[n]`, and the panel looked `serial0` up by its exact name, so it refused the serial console every Linux
  image in the catalog has. A numbered setting is now checked against its `[n]` entry, with or without a node to ask.
- **Add setting in an image's hardware added nothing.** It now adds the setting's row, which stays until you remove
  it, and offers a numbered setting at its next free number, such as `serial1`.
- **A new install sometimes failed to start.** The web, worker and scheduler containers filled the new `storage`
  volume at once, so one of them sometimes didn't start (`failed to mkdir .../convoy_storage/_data/logs: file exists`)
  and the installer stopped. The worker and scheduler now start after the web container.

### Security

- **Laravel 13.48, Guzzle 7.19.1 and Symfony 8.2.2.** They close the 42 advisories `composer audit` reported for
  alpha.3: 6 in Laravel, 2 in Guzzle and 34 in seven Symfony components, from Symfony's 16 December security release.
  The high-rated Guzzle one only affects PHP run by RoadRunner or Octane, which Convoy doesn't use.
- **PHP 8.4.29**, the 17 December security release ([PHP's changelog](https://www.php.net/ChangeLog-8.php#8.4.29)).
  The 6.0 alphas ran PHP 8.4.23, so they also missed the PHP2Shell fix in 8.4.27 (CVE-2026-109618, CVE-2026-109619)
  and the 19 November security release in 8.4.28, which fixed three bugs that can let someone run their own code on
  the panel's server.

## v6.0.0-alpha.3

Fixes for what alpha.2 users reported and what testing turned up after it: servers built from an image get a network
again, the panel hands out VMIDs itself, and the `convoy` command says what went wrong. It's still an alpha: keep
production panels on 5.x.

```bash
curl -fsSL https://install.convoypanel.com/6 | sudo bash -s -- --version 6.0.0-alpha.3
```

To move an earlier alpha install to this release, set `CONVOY_VERSION=6.0.0-alpha.3` in `/opt/convoy/.env` and run
`convoy upgrade`. Five migrations check the data they convert first, and stop the upgrade naming any rows they can't
convert: a block MAC address that isn't one, two accounts whose emails differ only in case, a value outside a column's
set, or a UUID or IP column holding something else. `convoy upgrade` prints that reason. Fix those rows, then run
`convoy up`.

### Fixed

- **Build & limits wouldn't save once a server had used any bandwidth.** Usage is counted in bytes, so the Current
  usage field held a fraction of a MiB, which the form refused. The field now shows two decimals and takes decimals.
- **Build & limits also wouldn't save when a server's monthly quota or backup storage wasn't a whole MiB,** which the
  API allows. Both fields now take decimals and save back the same number of bytes.
- **Saving Build & limits wrote back the bandwidth usage the page had loaded,** dropping whatever the usage sync had
  counted since. Usage is now sent only when it was edited.
- **The bandwidth usage sync could undo a usage edit or the monthly reset** made while it was reading a server's
  statistics. It now adds the new traffic to the stored count instead of writing back a total it read earlier.
- **Turning on a server's backup or bandwidth limit and saving without a number set it to 0.** For bandwidth, that's a
  quota of nothing, so the server was throttled. Build & limits now asks for a number, as New server does.
- **A user's Allocation card showed an empty bandwidth meter when every server had a quota of 0.** Those servers are
  throttled, so the meter now reads full.
- **A user, node, server, IP pool or storage page opened with an ID that doesn't exist stayed on loading placeholders.**
  It now shows the not-found page. With an ID that isn't a number, such as `/admin/users/abc`, the user's page also
  listed every server and audit event in the panel, because the requests went out without the user filter.
- **A server's page asked for its power state about 12 times a second**, and kept asking after the server was deleted.
  It now asks every 2 seconds. Pages that poll a server or node stop once it no longer exists.
- **Changing your email also saved your profile.** Confirming your password and submitting the new address each
  submitted the profile form behind the dialog, so "Profile updated" showed up as well. A refused email, password or
  profile change also left an uncaught error in the browser console.
- **Some dialogs showed an error toast on top of the field error when a value was refused**: Add user, Edit user, and
  the IP pool, block and address dialogs. They now show the field error only, and the IP dialogs no longer leave an
  uncaught error in the browser console.
- **More forms showed an error toast on top of the field error when a value was refused**: the storage, network
  interface, VLAN and NAT network dialogs, port forwards, backups, backup schedules and policies, firewall rules, image
  groups, attaching a node to an IP pool, relays, webhooks, roles, API tokens, SSH keys, sharing or renaming a server,
  the server password, presets, and the node, server and admin settings pages. They now show the field error only, and
  none of them leaves an uncaught error in the browser console.
- **An IP pool's Blocks and Nodes counts stayed at 0 after adding a block or attaching a node**, until the page was
  reloaded. They and the pool's capacity now update straight away.
- **Servers built from an image had no network.** The guest was created without a NIC, so `net0` and `ipconfig0` were
  never written and it booted with no network. It is now created with a VirtIO NIC on the server's bridge, with the
  VLAN tag and MAC address the network sync would set.
- **Editing an address block's gateway, or its MAC address typed in lowercase, didn't update its servers.** The new
  value was compared with itself after saving. Servers on the block are now re-synced when either one changes.
- **Searching address blocks failed with a server error** unless the search was an IP address. So did filtering them
  by base IP or gateway (`filter[base_ip]`, `filter[gateway]`) with something that isn't one.
- **Email addresses were case-sensitive.** An account saved as `Ada@example.com` couldn't sign in or reset its
  password as `ada@example.com`, and a second account could be made for the same mailbox in another case. Emails are
  now stored lowercase, and every address typed in is lowercased before it's looked up. The database refuses a
  second account whose address differs only by case. The upgrade lowercases existing addresses, and stops and names
  the accounts if two differ only by case.
- **Admin searches were case-sensitive** for nodes, address pools and blocks, users and servers.
- **Searching a pool's attached nodes listed interfaces from other pools** when the search matched a node's name.
- **A URL or API request naming a backup, ISO, image or webhook by something that isn't a UUID failed with a server
  error** instead of answering 404. So did one naming a user, node, pool or other record by something that isn't a
  number, and a server named by a number too large to be an ID. A server's short UUID now matches in any case, as
  its full UUID did.
- **Searching a node's addresses in the API (`/api/admin/nodes/{node}/addresses`) always failed with a server
  error.** It now matches part of the IP, the address ID, or the block's MAC address. Its `address` and `type`
  filters, which named columns that don't exist, are gone, and `filter[server_id]` with something that isn't an ID
  finds nothing instead of failing.
- **Two servers created at once could be given the same VMID**, and so could a server and a guest someone made in
  Proxmox while its image was still downloading. The panel now hands out VMIDs itself, one cluster (or standalone
  node) at a time, skipping every VMID a VM or container has and every one it has given a server. If Proxmox still
  finds the VMID taken when the guest is created, the server is moved to the next free one.
- **Deleting a server left its VMID in Proxmox's backup jobs, replication jobs and HA resources**, so the next guest
  given that VMID inherited them. The guest is destroyed with `purge` again.
- **Deleting a server left behind disks named for its VMID that its config didn't list,** such as one a failed disk
  operation left. They're now destroyed with the guest. Moving a server to another node still keeps them on the old
  node, since a node outside the cluster can use the same VMID.
- **`convoy artisan users:create` with no terminal made the user an administrator** unless `--admin` was given, and
  stopped at any other option it was missing with a bare `Required.`. It now names the options it needs. In a
  terminal, the administrator question defaults to no.
- **`convoy upgrade` with nothing new to install stopped and restarted the panel and reported success**, giving no
  sign that an install pinned to a release (`CONVOY_VERSION=6.0.0-alpha.1`) stays on it. It now says the panel
  already runs the newest release for the install, names the pin, and stops nothing. It also reports the panel's
  version when it's done, not Laravel's.
- **`convoy` run by a user who can't read `/opt/convoy/.env` failed with Docker Compose's `permission denied`**, and
  `convoy backup` called the bundled database an external one. It now says to run it with sudo.
- **`convoy artisan` with the stack stopped failed with database and Redis connection errors.** It now says to start
  the panel first.
- **`convoy shell web php -v` opened a shell and ignored the command.** A command after the service now runs in it.
  `convoy ps` passes its options on too.
- **When a migration stopped an upgrade, `convoy upgrade` waited five minutes for the panel, then only said to check
  the logs.** It now gives up as soon as the panel keeps restarting, and prints the error the panel logged, such as
  the migration's reason, with how to reach the database while the panel is down.
- **Admin API filters failed with a server error when given a value their column can't hold**, such as
  `filter[actor_id]=abc` on the audit log, an ID past the bigint range, `filter[since]=garbage`, or
  `filter[is_admin_only]=maybe` on image groups. Every ID, number, boolean, UUID, IP, MAC and date filter in the admin
  API now finds nothing for such a value. `since` and `until` take an ISO 8601 date or time, and one with an offset is
  converted to the panel's timezone instead of having the offset ignored.
- **Filtering an audit log by `batch` always failed with a server error**, in the admin API and on a server's
  activity feed. It now matches the batch's UUID.
- **An admin search with a comma in it failed with a server error**, and so did any filter given a nested value, such
  as `filter[name][a]=x`. A search is now read whole, commas included.
- **`/api/admin/images/schema?node_id=` with something that isn't an ID failed with a server error.** It now answers
  with the schema for no node.
- **Retyping an IPv6 address block's base IP in another form, such as written out in full, counted as moving the
  block.** The edit was refused if the block had addresses assigned, and otherwise deleted its free addresses. The same
  address in another form now leaves the block as it is. Creating or editing a block with a base IP that isn't an
  address answers with a validation error instead of a server error.
- **Saving the Superadmin role always failed, even with nothing changed.** Its permissions were compared with the
  empty list it stores instead of the full list the panel shows for it.

### Added

- **A VMID range per cluster, or per standalone node**, set on the node's settings page, so the panel's guests keep
  clear of the VMIDs other tools use. The panel counts up through the range, and once the top is used up it reuses
  the VMIDs below that have come free.

### Changed

- **Address block MAC addresses are shown uppercase and colon-separated**, the way Proxmox writes them, and stored as
  Postgres `macaddr`. One typed with dashes or dots is converted, instead of being stored as is and refused by
  Proxmox. A NIC whose MAC differs from its block's only in case is no longer rewritten, which unplugged it from the
  running guest. The upgrade stops and names any block whose stored MAC isn't one.
- **Server, user, backup and ISO UUIDs are stored as Postgres `uuid`, and the audit log's IP address as `inet`,** like
  the rest of the schema's.
- **Columns that hold one of a fixed set of values, such as a server's lifecycle or an address's state, refuse any
  other value.** The upgrade stops and names any row holding one.

## v6.0.0-alpha.2

Fixes to installing and running the alpha. It's still an alpha: keep production panels on 5.x.

```bash
curl -fsSL https://install.convoypanel.com/6 | sudo bash -s -- --version 6.0.0-alpha.2
```

To move an alpha.1 install to this release, set `CONVOY_VERSION=6.0.0-alpha.2` in `/opt/convoy/.env` and run
`convoy upgrade`.

### Fixed

- **`convoy artisan` commands that ask for input failed with "Required."**, `users:create` among them. The command
  checked for a terminal inside `$(...)`, where there never is one, so Artisan always ran non-interactively.
- **HTTPS on an IP install failed the TLS handshake** instead of showing the self-signed certificate. Browsers send no
  SNI for an IP, and behind Docker's port mapping Caddy had no name to pick a certificate by. `compose.yml` now sets
  `default_sni` to `APP_DOMAIN`, and `convoy upgrade` brings it to existing installs unless `compose.yml` was edited.
- **The installer couldn't ask for the domain and email under `curl | sudo bash`.** It stopped with "no terminal
  available". It now asks on the terminal.
- **The installer never printed the panel's URL or the administrator's password under `curl | sudo bash`.** Creating
  the administrator read the rest of the script from stdin, so the run ended there.
- **A failed install blocked the next one** with "a Convoy install already exists". The installer now prints how to
  clear the unfinished install and start over.
- **The installer's default, `--version 6`, stopped with "couldn't find a published Convoy 6 release"** while 6 has
  only test releases. It now names the newest one to pass. A version that doesn't exist, or GitHub's release list
  being unreachable, now fails with a message before the prompts and the Docker install, instead of after them or
  silently.
- **The installer needed python3**, which minimal Debian installs don't have. It now uses awk. It also checks for
  openssl before starting, and `.env` is readable only by root from the moment it's written.
- **The panel and the `convoy` command reported their version as `v6.0.0-alpha.1`**, with the tag's `v`.
- **The 6.x docs installed 5.x.** They used `install.convoypanel.com`, which serves the 5.x installer until 6 has a
  stable release. They now use `install.convoypanel.com/6`.

## v6.0.0-alpha.1

The rewritten panel: a new frontend, PostgreSQL instead of MySQL, Anchor instead of Coterm, and a container install.
It comes after 5.x, the transitional release of the 4.x panel.

This is an alpha. Use it for test installs and to rehearse the upgrade from 5.x on a copy of your data, and keep
production panels on 5.x. The installer only picks up full releases by default, so name this one:

```bash
curl -fsSL https://install.convoypanel.com/6 | sudo bash -s -- --version 6.0.0-alpha.1
```

To rehearse the upgrade, set `CONVOY_VERSION=6.0.0-alpha.1` in `/opt/convoy/.env` instead of `6`, which has no
release yet. Proxmox hosts need Anchor v0.1.0-alpha.2 or later from `apt.convoypanel.com`, and the bundled relay runs
that version.

### Upgrading

Upgrading is a one-time cutover with a maintenance window, not an in-place update. Customers' virtual machines keep
running throughout. Only the panel is offline.

- **Upgrade from 5.x.** 5.x moves an install onto PostgreSQL 17 and this container setup. A 4.x install goes through
  5.x first with `convoy import-v4`. Upgrading a 4.x database straight to this release stops before changing anything.
- **Add an image for every OS you offer.** Templates are gone and are not migrated. A template row is only a VMID,
  while an image needs the disks and their hardware profile.
- **Snapshots are gone.** Proxmox keeps existing snapshots, but the panel no longer takes or rolls them back. A server
  in the middle of a snapshot rollback comes back as ready.
- **Enroll each Proxmox host with Anchor.** Coterm is gone, and the panel reaches Proxmox only through Anchor. Nodes
  carried over from 4.x or 5.x can't be managed until their host is enrolled, from the command on the node's Settings
  page. The API tokens the panel stored for them are deleted on upgrade. Remove them from Proxmox afterwards.
- **Update your billing module and other API clients** for the changes in the table below.
- **Check mail after upgrading.** SMTP `MAIL_*` values are imported into the panel once and not read again.
- **Then upgrade with `convoy upgrade`.** On the 5.x host, set `CONVOY_VERSION=6` in `/opt/convoy/.env` and run
  `convoy upgrade`. 5.x stays on 5.x releases until you do. 6.x can't run the jobs 5.x queued, so the upgrade first
  waits up to 10 minutes for them to finish, and stops with the panel still on 5.x if they don't. Run it when no
  backup or server build is in progress. See [`docs/deployment.md`](docs/deployment.md#from-5x).

#### Breaking API changes

| What | 4.x and 5.x | After |
| --- | --- | --- |
| Power commands | `PATCH /api/client/servers/{server}/state` with `state` | `POST /api/client/servers/{server}/power` with `command`. `GET …/state` is unchanged. The admin and application APIs have the same pair. |
| Server status | `status` | `lifecycle`, `suspendedAt` and `powerState` |
| Statistics | `GET /api/client/servers/{server}/statistics` returns a bare array | The array is wrapped in `data` |
| SSO | `generate-sso-token` returns `token`, redeemed at `consume-token` | Returns `link`, a single-use signed URL that expires after `sso.link_ttl`. `consume-token` is gone. Each use is audited. |
| IP pools | `/api/application/address-pools` | Address block groups |
| Nodes | `POST /api/application/nodes` | Removed. Nodes join through Anchor enrollment. |
| Node connection | `port`, `token_id` and `token_secret` on nodes | Removed. The panel reaches each node's Proxmox API through Anchor, which keeps the API token on the node. |
| Locations | `/api/application/locations`, and `location_id` on nodes | Removed. Nodes have `tags`. Each node's location short code becomes a tag on upgrade. |
| Templates | `/api/application/nodes/{node}/template-groups` | Removed. Servers are built from images. |
| Yes-or-no fields | `root_admin` on users, `verify_tls` on nodes, `hidden` on ISOs, `start_on_completion` on server builds | `is_root_admin`, `should_verify_tls`, `is_admin_only` and `should_start_on_completion`. Responses spell them `isRootAdmin`, `shouldVerifyTls`, `isAdminOnly` and `shouldStartOnCompletion`. |

### Added

#### Installation and operations

- **One-command install.** `curl -fsSL https://install.convoypanel.com | sudo bash` sets up Docker, writes
  `/opt/convoy`, starts the stack and prints a URL and a temporary admin password. It runs on Debian 12/13, Ubuntu
  22.04/24.04, AlmaLinux 9/10 and Rocky Linux 9/10, on x86_64 or arm64. See [`docs/deployment.md`](docs/deployment.md).
- **Container image.** `ghcr.io/convoypanel/panel` runs as three containers, all required:
  - `web`: FrankenPHP, with automatic TLS over ACME.
  - `worker`: Horizon. Every Proxmox action is a queued job.
  - `scheduler`: runs the node and Anchor polls.
  - PostgreSQL 17 and Redis 8 are bundled, and either can be swapped for your own.
  - Installs run the `6` tag, so `convoy upgrade` takes 6.x releases but never 7.0 on its own. Set `CONVOY_VERSION`
    to `6.1` or an exact release such as `6.0.1` to pin one.
- **`convoy`.** The same command as 5.x's. `convoy upgrade` updates the command and `compose.yml` from the new
  release, lets the worker finish its jobs (every queued one, when it moves to a new major), backs up the database,
  then starts the new release and waits for it to report healthy. It also has `backup`, `logs`, `ps`, `artisan`,
  `shell`, `horizon` and `version`. `convoy support` sends a bundle of logs and diagnostics to the Convoy team, with
  secrets removed on the host first. See [`docs/support-bundle.md`](docs/support-bundle.md).
- **Configuration reference.** Every setting and its default is in `.env.reference` and explained in
  [`docs/configuration.md`](docs/configuration.md). `.env.example` keeps only what an install must set.
- **Update notices.** An hourly check of GitHub releases shows a newer version in Settings, on the dashboard and as a
  banner ([#72](https://github.com/ConvoyPanel/panel/issues/72)).
- **Audit log.** An append-only record of panel activity, with its own screen. It replaces the old activity log, which
  never recorded anything ([#53](https://github.com/ConvoyPanel/panel/issues/53)).
  - Sign-in, two-factor, credential and token events are kept for good. Others are pruned after a configurable window.
  - Entries keep the actor's name, so they survive the account being deleted.
  - `reveal_staff_identity` (off by default) shows customers an administrator's name instead of "Staff".
- **Mail.** SMTP is set under Settings, with a test that sends a real message and shows the mail server's own error.
  The password is write-only and encrypted at rest. Emails use the panel's own styling, dark mode included.

#### Nodes

- **Node status polling.** The scheduler polls every node each minute with a real Proxmox API call. The same poll
  records each guest's power state.
  - An unreachable node says why: powered off, firewalled, untrusted TLS certificate and so on.
  - A status the poll hasn't refreshed reads Unknown, so a stopped scheduler or queue shows up.
- **Tags.** Nodes have optional tags, such as `fra` or `nvme`, set in node settings. They replace locations and their
  page. The node list filters by tag.
- **Connection test.** Node settings can test the saved connection and fill in sockets, cores, CPUs and memory from the
  host.
- **Network interfaces.** Create, edit and delete them, and see each node's bridges and VLANs in a topology view.
- **Clusters.** Each node's Proxmox cluster is recorded, identified by its CA fingerprint so two clusters with the same
  name stay apart. VMIDs are checked for uniqueness per cluster.
- **Guests that move are followed.** When Proxmox moves a guest through HA recovery or migration, the poll moves the
  server to its new node, or flags it for an administrator if the move is ambiguous. Before, the server went stale
  without any sign ([#161](https://github.com/ConvoyPanel/panel/issues/161), in part).

#### Servers

- **Multiple disks.** Add extra disks at creation (`limits.disks[]`) or later from the admin Disks tab, then grow or
  remove them. Capacity is checked per storage across all of a server's disks.
- **Build presets.** Save a server's build as a preset and apply it in one pick when creating the next.
- **Provisioner scripts.** Scripts that run once inside a server on its first boot, for one-click installs or a
  monitoring agent on every server ([#188](https://github.com/ConvoyPanel/panel/issues/188)).
  - Admins write them under Provisioners and attach them to images, in order. Linux images only.
  - A provisioner can ask for fields, such as a domain. The admin create form, the reinstall form and the API
    (`provisioner_fields`) ask for them.
  - Scripts get the server's details and each field as `CONVOY_*` environment variables, never pasted into the script.
  - Anchor writes the scripts to the node as cloud-init vendor data and deletes them once they report back, or after
    `PROVISIONER_TIMEOUT_MINUTES`. The node needs an Anchor that reports `provisioning.snippets` and a storage with
    the Snippets content type.
- **Resource usage graphs.** CPU, memory, disk and network on one time axis, with live CPU and memory trends on the
  overview.
- **Firewall tab.**
  - Inbound and outbound chains, each ending in its default policy.
  - Logging per direction, drag-to-reorder, and an on/off switch per rule.
  - A rule dialog that asks for direction, allow or block, traffic, and source or destination. It offers the cluster's
    aliases, IP sets and groups by name.
  - Setting inbound to Drop with no rule allowing SSH asks for confirmation.
  - A parsed packet log.
  - The same is available over the client API.
- **Install progress.** Installing and rebuilding show each step as it runs, with Retry when it fails.
- **Power action tracking.** Client and admin server lists show running, stopped or unknown.
  - Power actions are tracked by their Proxmox task.
  - A second command while one is running gets a 409 `power_action_in_progress`.
  - One progress toast follows the action, through a reload, to success or failure.
- **Backup failure reasons.** A failed backup records why: storage exceeded, timeout or other. The owner sees the
  reason, and administrators also see Proxmox's own message.
- **Guest agent disk usage.** The overview reads disk usage from the QEMU guest agent when it's running, and shows the
  disk limit when it isn't.
- **Change a server's owner** under Build & limits → General. Everyone the server was shared with loses access, and
  the new owner's activity feed starts at the change. `user_id` on `PATCH /api/application/servers/{server}` does the
  same, and records `admin.server.owner-changed`.
- **Import existing VMs.** Servers → Import turns a VM already on a node into a server without rebuilding it.
  - Pick the guest, then set its owner, name and limits. CPU, memory and disks are read from the guest.
  - Every address ends up in a block or is removed from the guest. An address outside a usable block can be fixed from
    the wizard: add a block, attach its pool to the bridge, unreserve it, or release it from another server.
  - Interfaces past `net0` are removed, and the guest's network is synced once it's imported.
  - Templates, locked guests and guests without a static IP in their cloud-init config can't be imported.
  - **Import and add another** imports the guest and goes back to the guest list, keeping the limits for the next one.
  - The Application API has the same calls under `/api/application/servers/import/guests`. Each import records
    `admin.server.imported`.

#### Storage

- **Several storages per node**, replacing the storage names set on the node. ISOs and backups belong to a storage
  instead of a node.
- **Registered from Proxmox.** Pick a storage the node reports. Proxmox supplies its name, capacity, content types and
  whether it's shared. You add a display name and reserved headroom.
- **Real capacity.**
  - Live from Proxmox, or the last recorded figure when the node is down. The API says which in `capacitySource` and
    `observedAt`.
  - Shows physical use, what Convoy has allocated and what is untracked. Untracked space isn't shown for
    thin-provisioned and deduplicating backends.
- **Reserved headroom** is enforced when servers are created. An unreachable node doesn't block creation.
- **Shared storage** is one entry per cluster definition, linked to every node that reaches it. A fleet-wide Storage
  screen lists each pool once.
- **Storage page.** Lists what fills a storage, largest first: servers, backups and ISOs. Each can be deleted from
  there, and deleting a server needs its name typed.

#### Networking and IPAM

- **Address states.** Available, assigned or reserved. Network, broadcast and gateway are reserved automatically and
  can't be released. Administrators can reserve any other.
- **Block map.** A block of up to 4,096 addresses shows as a grid. Click or drag cells to select addresses for bulk
  reserve, release or delete. Every block shows its utilization.
- **VLANs** ([#150](https://github.com/ConvoyPanel/panel/issues/150)). VLAN-aware interfaces with a default tag,
  per-server overrides, and a per-node list of declared VLANs that a server's tag must come from.
- **Bridges from the node.** Adding a network interface lists the bridges Proxmox reports on the node, with their
  addresses and VLAN mode. A bridge Proxmox doesn't list can still be typed in, and is marked in the interface list.
- **NAT networks.** Administrators can create a NAT network from the node's network page. The panel creates a Proxmox
  SDN simple zone, vnet and subnet with SNAT, applies it, and adds an address pool for the subnet. Deleting the
  network removes all of it. Needs Proxmox VE 8.1 or later.
- **Port forwards.** An interface can allow port forwarding over a port range, with a limit per server and an
  optional public address to show customers. Customers with firewall access add, change and remove forwards on the
  server's Networking page. The panel sends each node's forwards to Anchor, which applies them as nftables DNAT rules
  and restores them after a reboot. Needs an Anchor version with port forwarding.

#### Accounts and sign-in

- **Account pages.** Users manage their profile and picture, an SSH keychain, personal API tokens and their active
  sessions, each of which can be signed out. Deleting a user ends their sessions.
- **Passkeys** for sign-in and identity confirmation, named after the authenticator that created them, such as
  "1Password" or "YubiKey 5 Series".
- **Two-factor** with an authenticator app, one sign-in challenge for whichever second factor an account has, and
  recovery codes. Passkey-only accounts get recovery codes too.
- **Single sign-on** with Google, GitHub, GitLab or any OpenID Connect provider (Keycloak, Authentik, Okta, Auth0,
  Azure AD and others), each enabled in configuration. Accounts link providers under Connected Accounts.

#### Administration

- **Invites.** A user created without a password gets a link to set their own. It's emailed when mail is set up and
  always shown to copy. A new link voids the old one. The link can also register a passkey instead of a password, and
  shows the account's recovery codes once. ([#55](https://github.com/ConvoyPanel/panel/issues/55))
- **Password reset.** Adds "Forgot password?" to the sign-in page, which emails a link that expires after 60 minutes.
  Resetting a password signs out every session. Off by default; turn it on under Settings → Accounts. It needs mail to
  be set up, and users who can't change their password can't reset it.
  ([#55](https://github.com/ConvoyPanel/panel/issues/55))
- **Server ready email.** When a new server finishes installing, its owner gets an email with its addresses and a link
  to it. On by default; turn it off under Settings → Accounts. ([#55](https://github.com/ConvoyPanel/panel/issues/55))
- **Credential review.** See and revoke an account's passkeys, SSH keys, API tokens, sign-in providers and two-factor.
  Administrators can't add credentials for another user.
- **Settings screen.** Bandwidth defaults, mail, updates, and the account policy that sets what users may change about
  their own account, pictures included.
- **Command palette.**

#### API

- **Token abilities.** Application tokens carry abilities per resource: `servers:read`, `servers:write`, `servers:*`
  or `*`. Write includes read.
- **Token network restrictions.** An application token can be limited to the networks it may be used from.
- **Personal access tokens** for the client API. They can't reach account settings.
- **API reference.** Generated from the code and served at `/api/docs` and `/api/docs/client`. See
  [`docs/api.md`](docs/api.md).
- **Server operations for application tokens.** Rebuilds, backups, firewall, credentials, hardware, consoles,
  sub-users and install progress are under `/api/application/servers/{server}/...`, on the same paths as the client
  API. Tokens skip identity confirmation, which only a browser session can complete.
- **Webhooks.** The panel POSTs signed events to a URL: any audit event, plus finished and failed installs,
  migrations and backups. Failed deliveries are retried and can be sent again. Manage them under Admin → Webhooks.
- **Idempotency keys.** A write sent again with the same `Idempotency-Key` returns the first response instead of
  running twice.
- **Rate limits.** 240 requests a minute for each token (`API_RATE_LIMIT`). Application tokens restricted to an IP
  allowlist aren't limited.
- **Token expiry** for application and personal tokens.
- **Token names in the audit log.** Changes made over the API show the token's name next to the actor, so two
  integrations that both act as System can be told apart. The name stays after the token is revoked, and the admin
  audit log API can be filtered by `api_token_id`.
- **`tokens:create`.** Creates an application token on the command line, so a new install can be set up without a
  browser.
- **External IDs** on servers and users, unique, and usable as a list filter.
- **Placement on create.** A server can be created with `node_tags` and the panel picks a node that has those tags,
  then its storage and bridge. With a `node_id` alone it picks the storage and bridge. `server_preset_uuid` fills in a saved preset.
- **SSH keys on create and rebuild,** in place of a password.
- **Safe config writes.** Writes carry Proxmox's config digest, so a change made on the node in between gets a 409
  instead of being overwritten.

### Changed

#### Platform

- **PostgreSQL 17 only.** See [Upgrading](#upgrading).
- **PHP 8.4, Laravel 12 and React 19.**
- **New frontend.** Rebuilt on a new component set, with a sidebar that switches to a server's own pages when you open
  one, admin navigation grouped by area, and tables that turn into rows on a phone. Page subtitles are gone, and page
  actions sit on a toolbar under the heading.

#### Nodes

- **Anchor replaces Coterm**, and nodes join by enrolling instead of being added by hand. Anchor is an agent on each
  Proxmox host that carries the browser consoles and reports on its host.
  - To add a node, run the install command from the panel on the host as root. The node is created when the host
    enrolls, from the hardware it reports. Tags entered on the enroll page are added to the node. Oversubscription
    starts at none and is set in node settings.
  - The panel makes every Proxmox API call through Anchor, which forwards it to the host's own API with a token it
    created there at enrollment. The panel stores no Proxmox credentials and doesn't need to reach port 8006. Each
    call is signed for that one request.
  - Once Anchor starts, the panel tries the host's name and then the address it enrolled from, and keeps the first
    that answers. If neither does, the node shows as unreachable with the reason. Correct its address in node
    settings.
  - TLS to an enrolled node is verified against its cluster's CA, so Proxmox's own certificate works without turning
    verification off. The hostname isn't checked against that CA, so a node reached over a VPN or tailnet address
    works too.
  - Anchor serves HTTPS on port 2115 with the node's Proxmox certificate, and the panel and relays reach it at the
    node's own address. Open that port to the panel and any relays. Browsers don't connect to it.
  - Anchor's settings are edited in the panel and reach each host with its next heartbeat. If a host can't start with
    new settings, it goes back to the old ones and the node page says why.
  - Enrollment keys are single-use and expire by default, and can be revoked.
  - The installation secret rotates on every enrollment, so a leaked `anchor.toml` stops working. Re-enrolling a node
    also replaces its API token.
  - An Anchor can reach the panel at a URL other than `APP_URL`.
  - A node's Settings page has the command that installs, updates or re-enrolls its Anchor.
  - Relays have their own screen. Add one with its public URL, then run the install command it shows.
  - A relay ships with the panel. The compose stack runs it at `/relay` on the panel's domain, and it's the default
    relay for nodes without one of their own. The default is set in Anchor settings.
  - Each node page has a Connectivity card. It shows whether the panel, the node's agent and browsers can reach each
    other and why not, and it's where the node's agent address, panel address and relay are changed.

#### Servers

- **Images replace templates.** An image definition holds the OS type, hardware settings and minimum resources. An
  image version is one build of its disks, and each server records the version it came from.
  - Hardware settings use a form generated from the node's own Proxmox API schema, so a bad key is refused on save
    instead of at first boot.
  - Images download through Proxmox's `download-url`, which verifies the checksum. A file can also be uploaded and
    served to the node over an expiring signed link.
- **The ISO library is panel-wide.** One entry per ISO instead of one per node, fetched onto a node the first time it
  is mounted there.
- **Server pages.** Settings is split into Networking, Storage, ISO library, Security and Rebuild tabs. Storage lists
  every attached device with its boot switch and boot order.
- **Consoles.** One split button that remembers the last type used.
  - The display console has a keys bar, scaling options and two-way clipboard.
  - New servers get the serial device the terminal console needs, and older ones can add it from the picker.
  - A failed console says why, such as the agent refusing, the agent being unreachable from the browser, or the guest
    having no display. It offers the fix where there is one.
- **Creating a server** asks only for name, hostname, owner, node, storage, image and password. The rest sits in
  summaries that open for editing.
- **Backups.** The create dialog asks for a name and keeps mode, compression and lock under Advanced. The quota sits in
  the backups view, and creating is disabled, with the reason, when the node has no backup-capable storage.
- **Admin servers.** The server page has copyable owner, VMID and UUID and a link to the client view of the same
  server. The servers list has bulk power actions and shows each server's owner and node.
- **OS logos.** Server lists, a server's sidebar, the image picker and the images page show each OS's own logo. A
  server keeps the image it was last installed or rebuilt from, so its logo is still known after deployment history is
  pruned.
- **Bandwidth limits** are a speed cap plus an overage penalty that applies once the quota is used. The penalty either
  throttles to a set rate or disconnects the network interface.
  - Both resolve per server, then per node, then from the default in Settings.
  - Each server's quota resets on its own day of the month.
  - Speed caps are sent to Proxmox in its decimal MB/s.
- **Root passwords** are set through cloud-init on every OS, Windows included. A running Windows server also gets its
  Administrator password right away through the QEMU guest agent, since cloudbase-init only applies it a few minutes
  into the next boot. When the agent can't be reached, the password applies at the next boot as before.
  - Windows passwords are checked against Windows' own rules when they're set, on the Security tab, on rebuild and on
    create. A password Windows would refuse used to fail silently at boot and leave the old one in place.
  - They're also checked for characters that don't survive the trip to the guest: anything outside a US keyboard, a
    leading or trailing space, and the few that break the cloud-init data.
- **Storage sizes** are shown in IEC units (MiB, GiB).
- **Sizes are stored in exact bytes.** Memory, disks, bandwidth, storages, backups, ISOs and image versions used to be
  stored in whole mebibytes, rounded down, so a 4,233,187-byte backup read "4 MiB". The upgrade converts existing
  values.

#### Networking and IPAM

- **Address block groups replace address pools.** A group holds address blocks and attaches to nodes. Existing pools
  are migrated.
- **Allocation.**
  - Numeric order, through one locked query, so two servers created at once can't get the same address.
  - Large IPv4 blocks and all IPv6 blocks create addresses as needed, which removes the 10,000-address IPv6 limit.
- **Assigning addresses** starts from the server and offers the next free one.

#### Administration

- **Admin dashboard.** The attention card names each record that needs a look and links to it, and the nodes table
  shows total datastore usage per node. Trends and sparklines appear when `VICTORIAMETRICS_URL` is set.
- **Users.** An administrator can't demote or delete their own account.

#### API

- **The Application API covers everything the admin panel does.** `/api/application` serves with a bearer token the
  same routes `/api/admin` serves with a session, so IPAM, storage, network interfaces and the overview are now
  reachable too.
- **Application tokens belong to the panel** instead of the administrator who created them, so they survive that
  administrator's deletion. A token can never create or revoke tokens.
- **Consistent errors.** `{ "message": "…", "code": "…" }` with a stable code.
- **Setting a server's password** with `PUT …/settings/auth` answers `200` with `isApplied`, whether the guest already
  has it, instead of `204`.

### Removed

- **Templates, snapshots, Coterm, and adding nodes by hand.** See [Upgrading](#upgrading).

### Fixed

- **Checksummed downloads always failed, ISOs included.** Convoy sent `algorithm` where Proxmox expects
  `checksum-algorithm`.
- **Network sync reset firewall default policies to ACCEPT** on every address change, rebuild and sync. It now only
  turns the firewall and IP filter on or off.
- **Backups requested as locked were saved unlocked.** The request was validated as `is_locked` but read as `locked`.
- **A disk resize during build could fail without anyone noticing**, leaving the guest at the image's disk size.
  Convoy now waits for the Proxmox task and retries one that timed out.
- **A killed worker could leave a server's jobs stuck forever.** Job locks now expire, and a job that finds one held
  waits and retries.
- **Setting SSH keys on a server failed with a 500** after the keys had been written, so the change went unaudited.
- **Application tokens saw the audit log and server lists the way a customer does**, with staff names, IP addresses
  and placement flags hidden.
- **Token requests to the client API started a session**, which stored a session row and set cookies on every call.
- **A personal access token scoped to `servers` couldn't call `GET /api/client/user`.**
- **Personal access tokens could only read.** Every other client API request made with one failed with 419 "CSRF token
  mismatch". The panel's CSRF check, which lets a valid token through, was never applied to those routes.
- **Progress bars drew the square of their value.** A 50% meter filled a quarter of its track, so storage, memory,
  bandwidth and capacity meters all read low. The bar was sized to the value and then shifted left by the remainder.

### Security

- **Identity confirmation** before creating or deleting API tokens and SSH keys, setting a server's root password, or
  rebuilding a server. A confirmation lasts five minutes. Without it, a stolen session could mint a full-access token
  that outlives logout and a password change.
- **Assigning an admin role** needs identity confirmation and then a second dialog that names the role and what it
  includes. So does adding permissions to a role that accounts hold. Taking a role or permission away doesn't. API
  tokens skip the identity step.
- **Changing your password** signs out every other session, replaces the remember-me token and emails the account
  owner.
- **Password policy.** At least 12 characters and at most 72 bytes, with no composition rules.
  - Checked against known breaches through Have I Been Pwned's k-anonymity API, skipped when it can't be reached.
  - Passwords set by an administrator follow the same policy.
- **Two-factor** counts as enabled only once a code from the authenticator has been entered. Accounts that already
  have a secret carry over as confirmed and are still challenged at sign-in.
- **Profile pictures** are decoded, cropped, scaled to at most 512 px and re-encoded as WebP, so uploaded bytes are
  never served. Images over 50 megapixels are refused.
- **Invite tokens** are stored only as a hash. An unknown, used or expired link gets the same answer.
- **Password reset requests** get the same answer whether or not the address has an account. Each account gets at most
  one link a minute, and each client at most five requests a minute.

## v4.6.1

### Security

- Fixed the client API resolving `{iso}` on its own rather than through the server it is nested under, which let a mount
  request name an ISO belonging to a node the caller has no server on. No practical exposure followed from it: an ISO is
  addressed by UUID, and the only place Convoy shows a non-administrator an ISO's UUID is the media list for a server on
  that ISO's own node, where mounting it is already allowed. Hidden ISOs were refused either way. The fix restores the
  scoped route-model binding that the rest of the client API relies on to keep one server's URL from reaching another
  server's resources.

  This describes the 4.x ISO model, in which a row belonged to one node and the same disc on four nodes was four rows.
  The library is panel-wide after 4.x: an ISO is offerable on every node, so there is no node boundary left for a mount
  request to cross and no relationship for the binding to scope through. The mount and unmount endpoints opt out of
  scoping deliberately there, gated on the hidden flag instead, which `RouteScopingTest` records and enforces.

### Fixed

- Fixed servers with no bandwidth limit being incorrectly rate limited to 1 MB/s ([#157](https://github.com/ConvoyPanel/panel/issues/157)).

## v4.6.1-rc.1

### Changes

- Fixed servers with no bandwidth limit being incorrectly rate limited to 1 MB/s ([#157](https://github.com/ConvoyPanel/panel/issues/157)).

## v4.2.4

### Changes

- Fixed a bug where initiating a backup with no compression fails. #87

## v4.2.3

### Changes

- Updated code for applying rate limits to NIC. Convoy will no longer override settings other than ratelimit, NIC
  model (e.g., e1000, vmxnet3, virtio, etc.), and firewall status.

#### From v4.2.2-rc.2

- Fix US keyboard characters validation #80
- Fixed a visual bug on the bandwidth usage card where the text wasn't centered.

#### From v4.2.2-rc.1

- Fix special character support in environment file.
- Added checks in server creation to use unique VMID. #78
- Add error messages instead of generic server error messages. #49
- Scope route model binding by default to prevent unauthorized access of related resources.
- Removed a lot of dead code.
- Added more tests (getting closer to full release! 😁😩).

#### From v4.2.1-rc.1

- Potential fix for disk resize timeout?

## v4.2.2-rc.2

### Changes

- Fix US keyboard characters validation #80
- Fixed a visual bug on the bandwidth usage card where the text wasn't centered.

## v4.2.2-rc.1

### Changes

- Fix special character support in environment file.
- Added checks in server creation to use unique VMID. #78
- Add error messages instead of generic server error messages. #49
- Scope route model binding by default to prevent unauthorized access of related resources.
- Removed a lot of dead code.
- Added more tests (getting closer to full release! 😁😩).

## v4.2.1-rc.1

### Changes

- Potential fix for disk resize timeout?

## v4.2.0-beta

### Changes

- Added server UUID copy to clipboard button in the admin area server table.
- Added ability to toggle TLS verification per node basis.

## v4.1.0-beta

### Changes

- Removed the `DB_ROOT_PASSWORD` variable from the environment file. It is now automatically generated, but we still
  aren't planning on using it.
- Added health checks to the Docker compose configuration to prevent the containers from exploding when its dependencies
  don't start up in time.

## v4.0.0-beta

If you use Convoy for a production or commercial environment/purpose, please subscribe to a
license [here](https://console.convoypanel.com). It supports my work, and you are also violating the license agreement
if you don't. Your deployment of Convoy may be disabled without warning if you don't adhere to the terms of the license
agreement.

### Changes

- **BREAKING**: Overhauled the IP address management system to add IP pools that can be shared among nodes. #51
- **BREAKING**: Fixed Coterm where it doesn't support multiple nodes #50
- Fixed inability to use special characters for Redis password.
- Fixed error when trying to parse a vm's disk that has no `size` attribute #48
- Fixed typo in the input labels on the node creation modal #42
- Fixed the mobile navigation menu where it won't automatically close when you click on a link #41
- Added ability to copy node and template IDs #40
- Fixed incorrect conversion from mebibytes to bytes of a server's bandwidth limit during manual server creation through
  the admin area UI #70
- Fixed missing SSO token creation endpoint
- Fixed bulk importing of IPv6 addresses #66
- Fixed inability to create servers with IP addresses.
- Fixed minor UI bug where addresses in IPAM won't optimistically update after making a change.
- Made the IPAM address table sort by descending.
- Removed API request throttling
- Increased Coterm session token lifetime from 30 seconds to a minute.
- Fixed cloning of VM's to the wrong storage location #64

## v4.0.0-rc.5

### Changes

- Fixed missing SSO token creation endpoint

## v4.0.0-rc.4

### Changes

- Fixed bulk importing of IPv6 addresses #66

## v4.0.0-rc.3

### Changes

- Fixed inability to create servers with IP addresses.
- Fixed minor UI bug where addresses in IPAM won't optimistically update after making a change.
- Made the IPAM address table sort by descending.

## v3.10.2-beta

### Changes

- Fixed cloning of VM's to the wrong storage location #64

## v4.0.0-rc.2

### Changes

- Removed API request throttling
- Increased Coterm session token lifetime from 30 seconds to a minute.
- Fixed cloning of VM's to the wrong storage location #64

## v4.0.0-rc.1

If you use Convoy for a production or commercial environment/purpose, please subscribe to a
license [here](https://console.convoypanel.com). It supports my work, and you are also violating the license agreement
if you don't. Your deployment of Convoy may be disabled without warning if you don't adhere to the terms of the license
agreement.

### Changes

- **BREAKING**: Overhauled the IP address management system to add IP pools that can be shared among nodes. #51
- **BREAKING**: Fixed Coterm where it doesn't support multiple nodes #50
- Fixed inability to use special characters for Redis password.
- Fixed error when trying to parse a vm's disk that has no `size` attribute #48
- Fixed typo in the input labels on the node creation modal #42
- Fixed the mobile navigation menu where it won't automatically close when you click on a link #41
- Added ability to copy node and template IDs #40

## v3.10.1-beta

### Fixes

- Fixed `workspace` image failing to build because PHP Composer hash changed from a recent update.

## v3.10.0-beta

### Additions

- Added ISO imports (thanks A LOTTTT Fro!!!)
- Added new logo courtesy of Yatin Manuel from [Halvex Inc.](https://halvex.net/)
    - This changelog was forgotten, so I will add it now

### Changes

- mind-numbing frontend refactorings

## v3.9.3-beta

### Fixes

- Fixed inability to successfully build the `workspace` container because the PHP Docker image recently upgraded from
  Debian 11 to 12 while Nodesource hasn't added stable support for Debian 12.

## v3.9.2-beta

### Fixes

- Fixed inability to save new password/ssh keys on Client > Server > Settings > Security > Authentication

## v3.9.1-beta

### Fixes

- Fixed coterm fields required when trying to update node information instead of updating Coterm information.

### Changes

- Reorganized frontend React Router routes

## v3.9.0-beta

The release candidate process for non-beta v3.9.0 was discontinued. Convoy will be keeping its beta status while more
improvements to the product are made.

If you are upgrading from v3.8.1-beta, keep note of these notices:

- v3.9.0-rc.9: :warning: This release may require you to regenerate your Proxmox API token credentials for each of your
  nodes with the implementation of encryption of node credentials in Convoy from this point on.
- v3.9.0-rc.3: :warning: This release makes changes to the data in your database. Rows that have a non-null `deleted_at`
  field in
  your `servers` and `users` table will be purged. If your routine relies on soft deletes, please make changes now to
  stop
  relying on them as they are removed in this update.

### Fixed

- Servers using IP addresses that they shouldn't have access to.

### Added

- Address pools (not in use yet)

### Changed

- IPAddress internal naming to Address
- SSO to use JWT instead of generating+saving tokens to the database

## v3.9.0-rc.9

:warning: This release may require you to regenerate your Proxmox API token credentials for each of your nodes with the
implementation of encryption of node credentials in Convoy from this point on.

### Added

- Coterm support (DEV PREVIEW)
- Encryption for PVE node credentials

### Fixed

- Potential security vulnerability allowing unauthorized users to access another user's server

## v3.9.0-rc.8

### Fixed

- Inability to reimport the same IP address across different nodes.

## v3.9.0-rc.7

### Fixed

- Password updating when marked optional in a server import

## v3.9.0-rc.6

### Fixed

- Email max length on the login screen

## v3.9.0-rc.5

### Fixed

- Password setting when rebuilding/creating a new server

## v3.9.0-rc.4

### Fixed

- Browser history hijacking on client server settings page

## v3.9.0-rc.3

:warning: This release makes changes to the data in your database. Rows that have a non-null `deleted_at` field in
your `servers` and `users` table will be purged. If your routine relies on soft deletes, please make changes now to stop
relying on them as they are removed in this update.

### Fixed

- Adding both a IPv4 and IPv6 address to a server

### Added

- Base code for adding translations/localizations to Convoy

### Removed

- Soft deletes from `servers` and `users` table

### Changes

- Some automatic refactors done by PHPStorm
- Renamed Media to Iso

## v3.9.0-rc.2

### Fixed

- Server reinstallations firing wrong job chain
- can sync server usages test
- ISO download progress monitor
- Backup creation progress monitor

## v3.9.0-rc.1

### Added

- Tests

### Changed

- Internal HTTP client from Guzzle to a wrapper of it from Laravel
- VM building, deletion, and server deletion logic
    - This should improve reliability of Convoy tremendously

## v3.8.1-beta

### Fixed

- Rate limit throttling

## v3.8.0-beta

### Changed

- Made system OS password optional if create server option isn't checked when creating a new server in the administrator
  area

## v3.7.5-beta

### Fixed

- English keyboard characters validation rule in create server modal in the administrator area.

### Changed

- Some minor refactoring that changed the namespacings of some files to improve code consistency.

## v3.7.4-beta

### Fixed

- Server power commands

## v3.7.3-beta

### Fixed

- Server deletion failing when the virtual machine is running

## v3.7.2-beta

### Fixed

- Error unmounting media (or ISOs) in the server control panel in the client area

## v3.7.1-beta

### Fixed

- Server bandwidth statistic not updating #14

## v3.7.0-beta

### Fixed

- Overallocation check logic whenever an administrator tries to update a server's build #16
- Issue where you can't use IPv6 for nameservers

### Changed

- Made account_password required by default for creating new servers and server installations
- Refactored all settings pages
- Refactored menu component to reduce bundle size
- Refactored Server Usages and Rate Limit sync for better scaling
- Minor frontend styling
- Refactored disk data transfer object
- All password inputs (except for Convoy user account password) has these two validation rules:
    1. `/^[A-Za-z0-9!@#$%^&*()_+\-=[\]{}|;\':",.\/<>?\\ ]*$/` for checking if the password contains only characters on
       the U.S. English keyboard.
    2. `/^(?=.*[a-z])(?=.*[A-Z])(?=.*[0-9])(?=.*[!@#\$%\^&\*])(?=.{8,})/` for checking if the password contains 8
       characters, 1 uppercase, 1 lowercase, 1 number and 1 special character.

### Added

- Search bars in the administrator area
- Log rotation for Laravel log file
- Proxmox user pruning to prune expired temporary NoVNC users

## v3.6.2-beta

### Fixed

- IP Addresses being clipped if too long in the UI (x2)
- Hostname validation regex in frontend
- Viewport glitch when a server name or hostname is too long
- Validation rule not catching special characters from other languages for OS password validation

### Note

If you are developing automation software for Convoy, please implement these regular expressions in your code.
Otherwise, your code will error when you send invalid requests.

- server `account_password` validation
    - `/^[A-z0-9!@£$%^&*()\'~*_+\-]+$/` to detect special characters from other language
    - `/^(?=.*[a-z])(?=.*[A-Z])(?=.*[0-9])(?=.*[!@#\$%\^&\*])(?=.{8,})/u` minimum password requirements
- server `hostname` validation
    - `/^(([a-zA-Z0-9]|[a-zA-Z0-9][a-zA-Z0-9\-]*[a-zA-Z0-9])\.)*([A-Za-z0-9]|[A-Za-z0-9][A-Za-z0-9\-]*[A-Za-z0-9])$/`

## v3.6.1-beta

### Fixed

- IP Addresses being clipped if too long in the UI
- Awkward delete address modal

## v3.6.0-beta

### Fixed

- IPv6 addresses wouldn't display in client area settings
- Confusing "account password" placeholder when creating a server in the admin area

### Added

- Ability to view IP addresses of a server on the dashboard in the client area

## v3.5.1-beta

### Added

- Support for hosting Convoy without a hostname

### Changed

- Default redis configuration in .env because some people were getting confused by the documentation

## v3.5.0-beta

### Changed

- Settings layout for client side server settings

### Fixed

- possibility that `address_ids` will cause an exception when it's null when creating a new server

## v3.4.0-beta

### Changed

- Refactored routes

### Added

- Navigation Bar Context. Now switching pages are even more seamless

## v3.3.0-beta

### Fixed

- Lack of cancel button when deleting an API key

### Added

- Ability for administrators to impersonate the client view for a server and also visit the server's configuration in
  the admin area.
- Warnings when creating a new node to disable privilege separation and grant root permissions.

## v3.2.0-beta

### Fixed

- Broken network syncing when updating an address's assigned server
- Text alignment for server counter on the users table in the admin area

### Added

- Hyperlinks to the owner on the servers table

## v3.1.2-beta

### Fixed

- Scoped routing bindings in RouteServiceProvider that were breaking some routes

## v3.1.1-beta

### Fixed

- Conflicting named routes that would break route optimization/caching

## v3.1.0-beta

### Fixed

- IP Address updating
- Server build updating

### Removed

- Option to sync or not sync network settings when deleting an IP address
    - The default behavior is always to sync

## v3.0.0-beta (Tuxedo)

### Fixed

- Server installs
- a bunch of other stuff

### Changed

- from proprietary hard-coded api tokens to Bearer tokens for the application/external api
- the whole entire frontend

### Added

- Server hostnames
- Node location grouping

### Notes

- This release is so big that I can't really summarize everything

![The maxwell cat meme is the mascot for v3](https://imgur.com/mowvogE.png)

## v2.0.3-beta

### Fixed

- Inability to delete IP address from the admin user interface

## v2.0.2-beta

### Fixed

- FQDN validator for the hostname field when adding a new node

## v2.0.1-beta

### Fixed

- Problem where validation errors for the SSH key wouldn't show up
- Bug where user couldn't unset a SSH key after saving one

## v2.0.0-beta (Bombay)

### Added

- Storing of CPU, memory, disk, snapshots, backups, and bandwidth limits
- Added server suspensions
- Added real-time status updates of server installs (though it will be deprecated in v3.x.x)
- Automatic bandwidth throttler when a user exceeds the bandwidth limit

### Changed

- Internally, server details are now passed around the application using Laravel Data by Spatie. Though in v3.x.x, we
  are planning on switching to Data Transfer Objects by Spatie. We pulled the wrong package and didn't realize until one
  month in using the package LOL.
- Virtual machines are now limited to one disk. Multiple disks may be supported when a daemon is available in the
  future.
- The built-in web server is now Caddy instead of Nginx. This provides auto SSL out of the box.

### Fixed

- The commands in the node viewing page for installing the VNC Broker and templates.

### Known Bugs

- The real-time server installation communication is known to be buggy and will be resolved in v3.x.x
- Editing the server field for IP Addresses will sometime result in the first server of the node to be used. This will
  be resolved in v3.x.x

![The Bombay cat breed is the mascot for v2](https://imgur.com/fP6oxn9.png)
<?php

namespace App\Enums\Server;

enum DeploymentType: string
{
    case INSTALL = 'install';
    case REINSTALL = 'reinstall';

    /**
     * Retired: a server created without its virtual machine, configured in
     * place of one that was never there. Nothing creates it any more, and the
     * case stays so the deployments recorded under it still load.
     */
    case IMPORT = 'import';

    /**
     * Moving an existing guest to another member of its cluster. Reuses the
     * deployment machinery for its steps and progress rather than growing a
     * second one -- the rebind itself is two columns, and the audit log already
     * records from, to and vmid.
     */
    case MIGRATE = 'migrate';
    case DELETE = 'delete';

    /**
     * Restoring a backup over the server: one step, the Proxmox restore task,
     * so a restore that fails says so the way any other deployment does.
     */
    case RESTORE = 'restore';
}

<?php

namespace App\Enums\Node;

enum ConnectivityPath: string
{
    /** The agent calling its node's Proxmox API, which carries every Proxmox call the panel makes. */
    case PROXMOX = 'proxmox';

    /** The agent's heartbeat to the panel, which is also how its settings reach it. */
    case AGENT_TO_PANEL = 'agent_to_panel';

    /** The panel calling the agent: Proxmox API calls, provisioner snippets, migrations, schema. */
    case PANEL_TO_AGENT = 'panel_to_agent';

    /** A browser console, through a relay or straight to the agent. */
    case CONSOLE = 'console';
}

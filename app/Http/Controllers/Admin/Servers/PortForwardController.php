<?php

namespace App\Http\Controllers\Admin\Servers;

use App\Http\Controllers\Client\Servers\PortForwardController as ClientPortForwardController;

/**
 * A server's NAT port forwards. The client controller, served to the admin and application APIs
 * (see FirewallController for why it is a subclass).
 */
class PortForwardController extends ClientPortForwardController {}

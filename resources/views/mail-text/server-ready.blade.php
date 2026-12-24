{{-- The plain text part of mail.server-ready. Every sentence of the built view belongs here too. --}}
{!! __('Hello :name,', compact('name')) !!}

{!! __(':server has finished installing and is ready to use.', compact('server')) !!}

{!! __('Open in Convoy') !!}: {!! $link !!}

{!! __('Don\'t have the password? Set a new one on the server\'s Security page.') !!}

@if ($ipv4)
{!! __('IPv4 address') !!}: {!! $ipv4 !!}
@endif
@if ($ipv6)
{!! __('IPv6 address') !!}: {!! $ipv6 !!}
@endif
@if ($user)
{!! __('User') !!}: {!! $user !!}
@endif
{!! __('Hostname') !!}: {!! $hostname !!}

--
{!! __('You received this because a server was created for your Convoy account.') !!}

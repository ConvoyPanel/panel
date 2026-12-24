{{-- The plain text part of mail.server-bandwidth. Every sentence of the built view belongs here too. --}}
{!! __('Hello :name,', compact('name')) !!}

{!! $text !!}

{!! __('Open in Convoy') !!}: {!! $link !!}

{!! __('Used') !!}: {!! $used !!}
{!! __('Resets on') !!}: {!! $resetsOn !!}

--
{!! __('You received this because you own this server in Convoy.') !!}

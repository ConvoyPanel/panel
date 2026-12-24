{{-- The plain text part of mail.server-suspended. Every sentence of the built view belongs here too. --}}
{!! __('Hello :name,', compact('name')) !!}

{!! __(':server has been stopped and can\'t be used until it\'s unsuspended.', compact('server')) !!}

{!! __('Contact your provider to get access back.') !!}

@if ($reason)
{!! __('Reason') !!}: {!! $reason !!}

@endif
{!! __('Open in Convoy') !!}: {!! $link !!}

--
{!! __('You received this because :server is in your Convoy account.', compact('server')) !!}

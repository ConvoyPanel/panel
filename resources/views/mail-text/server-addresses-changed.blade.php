{{-- The plain text part of mail.server-addresses-changed. Every sentence of the built view belongs here too. --}}
{!! __('Hello :name,', compact('name')) !!}

{!! $text !!}

{!! __('Update DNS records, bookmarks and SSH settings that use the old ones.') !!}

{!! __('Open in Convoy') !!}: {!! $link !!}

@foreach ($changes as [$label, $to, $from])
{!! $label !!}: {!! $to !!} ({!! __('was :from', compact('from')) !!})
@endforeach

--
{!! __('You received this because :server is in your Convoy account.', compact('server')) !!}

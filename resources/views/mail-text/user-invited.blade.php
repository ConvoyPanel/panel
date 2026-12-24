{{-- The plain text part of mail.user-invited. Every sentence of the built view belongs here too. --}}
{!! __('Hello :name,', compact('name')) !!}

{!! __('An account has been created for you on Convoy.') !!}

{!! __('Set your password') !!}: {!! $link !!}

{!! __('This link works once and expires in :expiry.', compact('expiry')) !!}

{!! __('If you weren\'t expecting this, ignore it. The account can\'t be used until the link is.') !!}

--
{!! __('You received this because an administrator created a Convoy account for this address.') !!}

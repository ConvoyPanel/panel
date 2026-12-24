{{-- The plain text part of mail.password-reset. Every sentence of the built view belongs here too. --}}
{!! __('Hello :name,', compact('name')) !!}

{!! __('Someone asked to reset the password on your Convoy account.') !!}

{!! __('Choose a new password') !!}: {!! $link !!}

{!! __('This link works once and expires in :expiry.', compact('expiry')) !!}

{!! __('If you didn\'t ask for this, ignore it. Your password stays the same unless the link is used.') !!}

--
{!! __('You received this because a password reset was requested for this address on Convoy.') !!}

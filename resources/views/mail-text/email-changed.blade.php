{{-- The plain text part of mail.email-changed. Every sentence of the built view belongs here too. --}}
{!! __('The email of your Convoy account was just changed to :email. Sign in with that address from now on.', compact('email')) !!}

{!! __('If you made this change, you can ignore this email.') !!}

@if ($ipAddress)
{!! __('Requested from') !!}: {!! $ipAddress !!}

@endif
{!! __('If you didn\'t, someone else has access to your account. Contact your hosting provider.') !!}

--
{!! __('You received this because this was the address of your Convoy account.') !!}

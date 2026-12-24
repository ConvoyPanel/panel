{{-- The plain text part of mail.password-changed. Every sentence of the built view belongs here too. --}}
{!! __('The password on your account was just changed, and every other signed-in device was signed out.') !!}

{!! __('If you made this change, you can ignore this email.') !!}

@if ($ipAddress)
{!! __('Requested from') !!}: {!! $ipAddress !!}

@endif
{!! __('If you didn\'t, someone else has access to your account. Reset your password now, then review your active sessions and two-factor settings.') !!}

@if ($resetLink)
{!! __('Reset password') !!}: {!! $resetLink !!}

@endif
--
{!! __('You received this because your Convoy password changed.') !!}

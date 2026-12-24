{{-- The plain text part of mail.test. Every sentence of the built view belongs here too. --}}
{!! __('Convoy sent this email with these settings.') !!}

{!! __('Host') !!}: {!! $host !!}
{!! __('Port') !!}: {!! $port !!}
{!! __('Encryption') !!}: {!! $encryption !!}
{!! __('From') !!}: {!! $fromAddress !!}

--
{!! __('You received this because someone sent a test email from the mail settings in Convoy.') !!}

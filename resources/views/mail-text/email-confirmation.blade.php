{{-- The plain text part of mail.email-confirmation. Every sentence of the built view belongs here too. --}}
{!! __('Hello,') !!}

{!! __('Open this link to use this address for your Convoy account. Until then, the account keeps its old address.') !!}

{!! __('Confirm this address') !!}: {!! $link !!}

{!! __('Address') !!}: {!! $email !!}
{!! __('Link expires') !!}: {!! $expiresOn !!}

--
{!! __('You received this because this address was entered for a Convoy account. If that wasn\'t you, ignore this email.') !!}

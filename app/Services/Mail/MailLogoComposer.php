<?php

namespace App\Services\Mail;

use Illuminate\Mail\Message;
use Illuminate\View\View;

/**
 * Gives every mail view the Convoy mark to print beside its name, and the language it's sent in.
 *
 * Attached inline as a PNG: Gmail and Outlook don't draw SVG, and linking to the panel would
 * leave a broken image whenever it can't be reached from the internet. The mark is `logoPath` in
 * Branding/Logo.tsx at 72px. The light one has a white outline so that it still shows in a client
 * that darkens the page without asking for the dark one.
 */
class MailLogoComposer
{
    public function compose(View $view): void
    {
        $view->with('lang', str_replace('_', '-', app()->getLocale()));

        $message = $view->getData()['message'] ?? null;

        if (! $message instanceof Message) {
            return;
        }

        $view->with([
            'logo' => $message->embed(resource_path('images/mail/logo.png')),
            'logoDark' => $message->embed(resource_path('images/mail/logo-dark.png')),
        ]);
    }
}

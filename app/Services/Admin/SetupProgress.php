<?php

namespace App\Services\Admin;

use App\Data\Admin\Overview\SetupData;
use App\Models\AddressBlock;
use App\Models\ImageDefinition;
use App\Models\Node;
use App\Models\Server;
use App\Services\Mail\MailConfigurator;
use App\Settings\MailSettings;

class SetupProgress
{
    public function __construct(private MailConfigurator $mail, private MailSettings $mailSettings) {}

    /** Null once every step is done. */
    public function check(): ?SetupData
    {
        // A panel with a server got there without the steps before it, for example by importing.
        $hasServer = Server::query()->exists();

        $setup = new SetupData(
            hasNode: $hasServer || Node::query()->exists(),
            hasAddresses: $hasServer || AddressBlock::query()->exists(),
            hasImage: $hasServer || ImageDefinition::query()->exists(),
            hasMail: $this->mail->isConfigured(),
            isMailSkipped: $this->mailSettings->is_skipped,
            hasServer: $hasServer,
        );

        return $setup->isFinished() ? null : $setup;
    }
}

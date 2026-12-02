<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Support\Mail;

use App\Modules\Integrations\Models\Integration;
use InvalidArgumentException;

/** The driver for an integration's provider. */
class Mailboxes
{
    public static function driver(Integration $integration): MailboxDriver
    {
        return match ($integration->provider) {
            'microsoft' => app(OutlookDriver::class),
            'google' => app(GmailDriver::class),
            'imap' => app(ImapDriver::class),
            default => throw new InvalidArgumentException("No mailbox driver for [{$integration->provider}]."),
        };
    }
}

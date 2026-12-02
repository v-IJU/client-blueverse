<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Support\Mail;

use App\Modules\Integrations\Models\Integration;
use Symfony\Component\Mime\Email;

/**
 * A connected mailbox. Each driver turns its provider's API into these four calls, so Tickets (and
 * anything else) works the same for Gmail, Outlook and IMAP.
 */
interface MailboxDriver
{
    /**
     * New emails since the last run, oldest first. Saves its own cursor on the integration's settings
     * (the caller saves the model).
     *
     * @return list<FetchedEmail>
     */
    public function fetch(Integration $integration, int $limit): array;

    /** After an email was handled: mark it read in the mailbox. */
    public function markProcessed(Integration $integration, FetchedEmail $email): void;

    /** Send from the connected address. Returns the provider's id for the sent message, if any. */
    public function send(Integration $integration, Email $email, ?string $threadId = null): ?string;

    /** "Test connection": throws with a readable message when something is wrong. */
    public function test(Integration $integration): void;
}

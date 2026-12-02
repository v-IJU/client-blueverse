<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Support\Mail;

use App\Modules\Integrations\Models\Integration;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Symfony\Component\Mime\Email;

/**
 * Outlook.com / Microsoft 365 through Microsoft Graph (no IMAP: it is often switched off on company
 * mailboxes). Reads the Inbox by received time, downloads each message as MIME, sends MIME.
 */
class OutlookDriver implements MailboxDriver
{
    use OAuthHttp;

    private const GRAPH = 'https://graph.microsoft.com/v1.0';

    public function fetch(Integration $integration, int $limit): array
    {
        $since = CarbonImmutable::parse((string) $integration->setting('cursor', now()->subHours((int) config('integrations.mail.first_sync_hours', 24))->toIso8601String()));

        $list = $this->api($integration, fn (PendingRequest $http) => $http->get(self::GRAPH.'/me/mailFolders/inbox/messages', [
            '$select' => 'id,receivedDateTime,conversationId',
            '$filter' => 'receivedDateTime ge '.$since->utc()->format('Y-m-d\TH:i:s\Z'),
            '$orderby' => 'receivedDateTime asc',
            '$top' => $limit,
        ]))->json('value', []);

        $emails = [];
        foreach ($list as $item) {
            $raw = $this->api($integration, fn (PendingRequest $http) => $http->accept('*/*')->get(self::GRAPH.'/me/messages/'.rawurlencode($item['id']).'/$value'))->body();
            $received = CarbonImmutable::parse($item['receivedDateTime']);
            $emails[] = new FetchedEmail($item['id'], $raw, $received, $item['conversationId'] ?? null);
            $since = $received->max($since);
        }
        // "ge" includes the newest one again next time; Tickets skips emails it already has.
        $integration->putSetting('cursor', $since->toIso8601String());

        return $emails;
    }

    public function markProcessed(Integration $integration, FetchedEmail $email): void
    {
        $this->api($integration, fn (PendingRequest $http) => $http->patch(self::GRAPH.'/me/messages/'.rawurlencode($email->externalId), ['isRead' => true]));
    }

    public function send(Integration $integration, Email $email, ?string $threadId = null): ?string
    {
        // Graph accepts the whole MIME message, base64 encoded, so our Message-ID / In-Reply-To headers are kept.
        $mime = base64_encode($email->toString());
        $this->api($integration, fn (PendingRequest $http) => $http->withBody($mime, 'text/plain')->post(self::GRAPH.'/me/sendMail'));

        return null;
    }

    public function test(Integration $integration): void
    {
        $this->api($integration, fn (PendingRequest $http) => $http->get(self::GRAPH.'/me/mailFolders/inbox', ['$select' => 'id,totalItemCount']));
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Support\Mail;

use App\Modules\Integrations\Models\Integration;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Symfony\Component\Mime\Email;

/** Gmail / Google Workspace through the Gmail API (Google's recommended way, not IMAP). */
class GmailDriver implements MailboxDriver
{
    use OAuthHttp;

    private const API = 'https://gmail.googleapis.com/gmail/v1/users/me';

    public function fetch(Integration $integration, int $limit): array
    {
        $since = (int) $integration->setting('cursor', now()->subHours((int) config('integrations.mail.first_sync_hours', 24))->timestamp);

        // Inbox only, not mail we sent, newer than the cursor (Gmail's "after:" works in seconds).
        $ids = $this->api($integration, fn (PendingRequest $http) => $http->get(self::API.'/messages', [
            'q' => 'in:inbox -from:me after:'.($since - 1),
            'maxResults' => $limit,
        ]))->json('messages', []);

        $emails = [];
        foreach (array_reverse($ids) as $ref) {   // the API lists newest first
            $message = $this->api($integration, fn (PendingRequest $http) => $http->get(self::API.'/messages/'.$ref['id'], ['format' => 'raw']))->json();
            $raw = (string) base64_decode(strtr((string) $message['raw'], '-_', '+/'));
            $received = CarbonImmutable::createFromTimestampMs((int) $message['internalDate']);
            $emails[] = new FetchedEmail($message['id'], $raw, $received, $message['threadId'] ?? null);
            $since = max($since, $received->timestamp);
        }
        $integration->putSetting('cursor', $since);

        return $emails;
    }

    public function markProcessed(Integration $integration, FetchedEmail $email): void
    {
        $this->api($integration, fn (PendingRequest $http) => $http->post(self::API.'/messages/'.$email->externalId.'/modify', ['removeLabelIds' => ['UNREAD']]));
    }

    public function send(Integration $integration, Email $email, ?string $threadId = null): ?string
    {
        $body = ['raw' => rtrim(strtr(base64_encode($email->toString()), '+/', '-_'), '=')];
        if ($threadId) {
            $body['threadId'] = $threadId;   // keeps the reply in the same Gmail conversation
        }

        return $this->api($integration, fn (PendingRequest $http) => $http->post(self::API.'/messages/send', $body))->json('id');
    }

    public function test(Integration $integration): void
    {
        $this->api($integration, fn (PendingRequest $http) => $http->get(self::API.'/profile'));
    }
}

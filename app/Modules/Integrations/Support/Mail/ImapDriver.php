<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Support\Mail;

use App\Modules\Integrations\Models\Integration;
use Carbon\CarbonImmutable;
use RuntimeException;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mime\Email;
use Throwable;
use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\ClientManager;
use Webklex\PHPIMAP\Exceptions\AuthFailedException;
use Webklex\PHPIMAP\Folder;

/**
 * Any IMAP/SMTP mailbox (cPanel, Zoho, Hostinger, Yandex…) with a password or app password.
 * Credentials (encrypted on the integration):
 *   imap_host, imap_port, imap_encryption (ssl|starttls|none), username, password, folder
 *   smtp_host, smtp_port, smtp_encryption (ssl|starttls|none), smtp_username, smtp_password (default: same login)
 */
class ImapDriver implements MailboxDriver
{
    /** Server answers that mean "login refused" (Gmail, Outlook, Dovecot, cPanel…). */
    private const LOGIN_REFUSED = '/AUTHENTICATIONFAILED|AUTHENTICATE failed|LOGIN failed|Invalid credentials|authentication failed|Web login required|Application-specific password|Too many simultaneous connections|Account exceeded|\[ALERT\]/i';

    /** @var array<int, Client> one connection per integration during a run */
    private array $clients = [];

    public function fetch(Integration $integration, int $limit): array
    {
        $folder = $this->folder($integration);
        $lastUid = $integration->setting('last_uid');

        if ($lastUid === null) {
            // First run: mail from the last day, then continue by UID.
            $messages = $folder->query()->since(now()->subHours((int) config('integrations.mail.first_sync_hours', 24)))
                ->leaveUnread()->setFetchOrder('asc')->limit($limit)->get();
        } else {
            $messages = $folder->query()->all()->leaveUnread()->setFetchOrder('asc')->limit($limit)->getByUidGreater((int) $lastUid);
        }

        $emails = [];
        $maxUid = (int) $lastUid;
        foreach ($messages as $message) {
            $uid = (int) $message->getUid();
            $raw = rtrim($message->getHeader()->raw)."\r\n\r\n".$message->getRawBody();
            $date = $message->getDate()->first();
            $emails[] = new FetchedEmail((string) $uid, $raw, $date ? CarbonImmutable::parse((string) $date) : CarbonImmutable::now());
            $maxUid = max($maxUid, $uid);
        }
        usort($emails, fn (FetchedEmail $a, FetchedEmail $b) => (int) $a->externalId <=> (int) $b->externalId);
        if ($emails !== [] || $lastUid === null) {
            $integration->putSetting('last_uid', $maxUid ?: $this->currentMaxUid($folder));
        }

        return $emails;
    }

    public function markProcessed(Integration $integration, FetchedEmail $email): void
    {
        $this->folder($integration)->query()->getMessageByUid((int) $email->externalId)->setFlag('Seen');
    }

    public function send(Integration $integration, Email $email, ?string $threadId = null): ?string
    {
        $this->smtp($integration)->send($email);

        return null;
    }

    public function test(Integration $integration): void
    {
        $this->folder($integration);
        try {
            $smtp = $this->smtp($integration);
            $smtp->start();
            $smtp->stop();
        } catch (Throwable $e) {
            throw new RuntimeException('IMAP works, but sending (SMTP) failed: '.$e->getMessage(), 0, $e);
        }
    }

    private function folder(Integration $integration): Folder
    {
        $client = $this->client($integration);
        $path = (string) ($integration->credentials['folder'] ?? 'INBOX');
        $folder = $client->getFolderByPath($path);
        if (! $folder) {
            throw new RuntimeException("Folder \"{$path}\" was not found in the mailbox.");
        }

        return $folder;
    }

    private function client(Integration $integration): Client
    {
        if (isset($this->clients[$integration->id]) && $this->clients[$integration->id]->isConnected()) {
            return $this->clients[$integration->id];
        }
        $c = (array) $integration->credentials;
        $encryption = (string) ($c['imap_encryption'] ?? 'ssl');
        $client = (new ClientManager)->make([
            'host' => $c['imap_host'] ?? '',
            'port' => (int) ($c['imap_port'] ?? 993),
            'encryption' => match ($encryption) {
                'ssl' => 'ssl', 'starttls' => 'starttls', default => false
            },
            'validate_cert' => (bool) ($c['validate_cert'] ?? true),
            'username' => $c['username'] ?? '',
            'password' => $c['password'] ?? '',
            'protocol' => 'imap',
            'timeout' => 30,
        ]);
        try {
            $client->connect();
        } catch (Throwable $e) {
            // Login refused: webklex raises AuthFailedException or a plain server error ("NO [AUTHENTICATIONFAILED] …").
            // Keep the server's own words: they say whether it's the password or a busy server.
            if ($e instanceof AuthFailedException || preg_match(self::LOGIN_REFUSED, $e->getMessage())) {
                $said = trim((string) preg_replace('/\s+/', ' ', $e->getMessage()));
                throw new LoginRejected('The mail server refused the login'.($said !== '' ? ' ('.str($said)->limit(160).')' : '').'.', 0, $e);
            }
            throw new RuntimeException('Could not connect to '.($c['imap_host'] ?? 'the IMAP server').': '.$e->getMessage(), 0, $e);
        }

        return $this->clients[$integration->id] = $client;
    }

    private function smtp(Integration $integration): EsmtpTransport
    {
        $c = (array) $integration->credentials;
        $encryption = (string) ($c['smtp_encryption'] ?? 'ssl');
        $transport = new EsmtpTransport((string) ($c['smtp_host'] ?? ''), (int) ($c['smtp_port'] ?? 465), $encryption === 'ssl');
        if ($encryption === 'none') {
            $transport->setAutoTls(false);
        }
        if (! ($c['validate_cert'] ?? true)) {
            $stream = $transport->getStream();
            if ($stream instanceof SocketStream) {
                $stream->setStreamOptions(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
            }
        }
        $transport->setUsername((string) ($c['smtp_username'] ?? '') ?: (string) ($c['username'] ?? ''));
        $transport->setPassword((string) ($c['smtp_password'] ?? '') ?: (string) ($c['password'] ?? ''));

        return $transport;
    }

    private function currentMaxUid(Folder $folder): int
    {
        $status = $folder->examine();

        return max(0, (int) ($status['uidnext'] ?? 1) - 1);
    }
}

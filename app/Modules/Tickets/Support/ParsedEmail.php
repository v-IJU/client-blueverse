<?php

declare(strict_types=1);

namespace App\Modules\Tickets\Support;

use Throwable;
use Webklex\PHPIMAP\Message;

/**
 * A raw email (MIME) turned into what Tickets needs: who, subject, threading headers, bodies,
 * attachments, and whether it's an automatic message (out-of-office, bounce, newsletter).
 */
final class ParsedEmail
{
    /** @var array<string, string> lower-case header name → decoded value */
    public array $headers = [];

    public string $subject = '';

    public string $fromEmail = '';

    public string $fromName = '';

    public ?string $replyTo = null;

    /** @var list<string> */
    public array $to = [];

    /** @var list<string> */
    public array $cc = [];

    public ?string $messageId = null;

    public ?string $inReplyTo = null;

    /** @var list<string> */
    public array $references = [];

    public string $html = '';

    public string $text = '';

    /** @var list<array{name: string, mime: string, content: string, content_id: string|null}> */
    public array $attachments = [];

    public static function fromRaw(string $raw): self
    {
        $email = new self;
        [$head] = preg_split("/\r?\n\r?\n/", $raw, 2) + [''];
        $email->headers = self::headers($head);

        $email->subject = trim(self::decode($email->headers['subject'] ?? '')) ?: '(no subject)';
        [$email->fromEmail, $email->fromName] = self::address($email->headers['from'] ?? '');
        $email->replyTo = isset($email->headers['reply-to']) ? self::address($email->headers['reply-to'])[0] : null;
        $email->to = self::addresses($email->headers['to'] ?? '');
        $email->cc = self::addresses($email->headers['cc'] ?? '');
        $email->messageId = self::ids($email->headers['message-id'] ?? '')[0] ?? null;
        $email->inReplyTo = self::ids($email->headers['in-reply-to'] ?? '')[0] ?? null;
        $email->references = self::ids($email->headers['references'] ?? '');

        try {
            $message = Message::fromString($raw);
            $email->html = (string) $message->getHTMLBody();
            $email->text = (string) $message->getTextBody();
            foreach ($message->getAttachments() as $attachment) {
                $email->attachments[] = [
                    'name' => (string) ($attachment->getName() ?: 'attachment'),
                    'mime' => (string) ($attachment->getMimeType() ?: 'application/octet-stream'),
                    'content' => (string) $attachment->getContent(),
                    'content_id' => trim((string) $attachment->id, '<>') ?: null,
                ];
            }
        } catch (Throwable $e) {
            report($e);
            $email->text = (string) (preg_split("/\r?\n\r?\n/", $raw, 2)[1] ?? '');
        }

        return $email;
    }

    /**
     * Out-of-office, auto-replies, bounces and bulk mail: never open tickets for these and never answer
     * them (that's how mail loops start).
     */
    public function isAutomated(): bool
    {
        $h = $this->headers;
        $autoSubmitted = strtolower($h['auto-submitted'] ?? 'no');

        return $autoSubmitted !== 'no'
            || isset($h['x-autoreply']) || isset($h['x-autorespond']) || isset($h['x-autoresponse'])
            || in_array(strtolower(trim($h['precedence'] ?? '')), ['bulk', 'junk', 'auto_reply', 'list'], true)
            || str_contains(strtolower($h['x-auto-response-suppress'] ?? ''), 'all')
            || preg_match('/^(mailer-daemon|postmaster|no-?reply|do-?not-?reply)@/i', $this->fromEmail) === 1
            || trim($h['return-path'] ?? '') === '<>';
    }

    /** Message-IDs this email answers (newest first): for finding the ticket. @return list<string> */
    public function threadIds(): array
    {
        return array_values(array_unique(array_filter([$this->inReplyTo, ...array_reverse($this->references)])));
    }

    /** @return array<string, string> */
    private static function headers(string $head): array
    {
        $headers = [];
        $unfolded = preg_replace("/\r?\n[ \t]+/", ' ', $head) ?? $head;
        foreach (preg_split("/\r?\n/", $unfolded) ?: [] as $line) {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $name = strtolower(trim($name));
                $headers[$name] ??= trim($value);   // first occurrence wins
            }
        }

        return $headers;
    }

    private static function decode(string $value): string
    {
        if (! str_contains($value, '=?')) {
            return $value;
        }
        $decoded = @iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');

        return $decoded !== false ? $decoded : mb_decode_mimeheader($value);
    }

    /** @return array{0: string, 1: string} email, name */
    private static function address(string $value): array
    {
        $value = self::decode($value);
        if (preg_match('/^\s*"?(.*?)"?\s*<([^>]+)>/', $value, $m)) {
            return [strtolower(trim($m[2])), trim($m[1], " \t\"'")];
        }
        preg_match('/[^\s<>"]+@[^\s<>",;]+/', $value, $m);

        return [strtolower($m[0] ?? ''), ''];
    }

    /** @return list<string> */
    private static function addresses(string $value): array
    {
        preg_match_all('/[^\s<>"\',;:]+@[^\s<>"\',;]+/', self::decode($value), $m);

        return array_values(array_unique(array_map('strtolower', $m[0])));
    }

    /** @return list<string> */
    private static function ids(string $value): array
    {
        preg_match_all('/<([^<>\s]+)>/', $value, $m);

        return $m[1] !== [] ? $m[1] : array_values(array_filter([trim($value, " <>\t")]));
    }
}

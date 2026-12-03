<?php

declare(strict_types=1);

namespace App\Modules\Tickets\Support;

/** Settings → Tickets. */
class TicketSettings
{
    public static function prefix(): string
    {
        $prefix = strtoupper(preg_replace('/[^A-Za-z]/', '', (string) setting('ticket_prefix', 'TKT')) ?: 'TKT');

        return substr($prefix, 0, 8);
    }

    public static function autoAcknowledge(): bool
    {
        return (bool) setting('ticket_auto_acknowledge', true);
    }

    public static function acknowledgeMessage(): string
    {
        return (string) (setting('ticket_acknowledge_message') ?: "Hi {name},\n\nThanks for contacting us. We have received your request ({ticket}) and will reply as soon as possible.\n\nYou can reply to this email to add more details.\n\n{site}");
    }

    public static function signature(): string
    {
        return (string) setting('ticket_signature', "{agent}\n{site}");
    }

    /** assignee_managers (default) | assignee | everyone */
    public static function notifyNew(): string
    {
        $value = (string) setting('ticket_notify_new', 'assignee_managers');

        return in_array($value, ['assignee_managers', 'assignee', 'everyone'], true) ? $value : 'assignee_managers';
    }

    public static function reopenClosed(): bool
    {
        return (bool) setting('ticket_reopen_closed', true);
    }

    /** @param array<string, string> $values */
    public static function fill(string $template, array $values): string
    {
        return strtr($template, collect($values)->mapWithKeys(fn ($v, $k) => ['{'.$k.'}' => $v])->all());
    }
}

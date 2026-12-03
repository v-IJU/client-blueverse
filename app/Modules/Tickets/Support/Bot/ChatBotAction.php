<?php

declare(strict_types=1);

namespace App\Modules\Tickets\Support\Bot;

/**
 * A project-specific bot lookup (order status, appointment, fee due…). Create one with
 * `php artisan make:bot-action OrderStatus` (app/Bot/*Action.php is found automatically), or list a
 * class from elsewhere in config/chatbot.php → "actions". It then appears in the bot builder.
 * Guide: WEBSITE_CHAT.md §12.
 *
 * Always check the visitor may see the data (e.g. order number AND the phone on that order).
 */
interface ChatBotAction
{
    /** Unique key, e.g. "order-status". */
    public function key(): string;

    /** Name in the bot builder, e.g. "Order status". */
    public function label(): string;

    /**
     * What to ask the visitor.
     *
     * @return list<array{name: string, label: string, type?: string, required?: bool}>
     */
    public function fields(): array;

    /**
     * Answer for the visitor (plain text). Return a helpful "not found" text instead of throwing.
     *
     * @param  array<string, string>  $fields
     */
    public function handle(array $fields): string;
}

<?php

use App\Modules\Tickets\Support\Bot\Actions\TicketStatusAction;

/*
| Website chat bot (WEBSITE_CHAT.md §11). Menus and answers are built in the admin
| (Integrations › Website chat › Bot). This file is for developers: project actions and tuning.
*/

return [

    /*
    | Project actions: live lookups that need code (and a check that the visitor may see the data),
    | e.g. "Where's my order?". WEBSITE_CHAT.md §12.
    |
    | Easiest: php artisan make:bot-action OrderStatus → app/Bot/OrderStatusAction.php. Every
    | app/Bot/*Action.php is found automatically. List classes here only if they live elsewhere
    | (e.g. inside a module). Each one implements App\Modules\Tickets\Support\Bot\ChatBotAction.
    */
    'actions' => [
        TicketStatusAction::class,
        // App\Bot\OrderStatusAction::class,
    ],

    'search' => [
        'show_from' => 0.3,     // FAQ match score (0–1) needed to show an answer
        'confident' => 0.6,     // above this the bot answers directly, below it says "here's what I found"
        'max_results' => 3,
    ],

    'webhook_timeout' => 8,     // seconds
];

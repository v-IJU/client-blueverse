<?php

declare(strict_types=1);

namespace App\Modules\Tickets\Controllers\Content;

use App\Http\Controllers\Controller;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Support\ChatWidget;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Website chat widget API (used by /chat-widget.js, on this site or a separate frontend).
 * The visitor's token goes in the X-Chat-Token header.
 */
#[Group('Content · Chat', 'Website chat widget: every chat becomes a ticket. Token in X-Chat-Token.', weight: 35)]
class ChatController extends Controller
{
    /**
     * Widget settings
     *
     * @unauthenticated
     */
    public function config(): JsonResponse
    {
        return response()->json(['data' => ChatWidget::config()])->header('Cache-Control', 'public, max-age=60');
    }

    /**
     * Start a chat
     *
     * Creates a ticket and returns the visitor's token (store it; it's the only way back to this chat).
     * Limited to 5 a minute per visitor. Send a hidden empty "website" field (honeypot).
     *
     * @bodyParam name string required Example: Priya
     * @bodyParam email string required Example: priya@example.com
     * @bodyParam message string required Example: Do you deliver to Coimbatore?
     * @bodyParam page string Page the chat started on. Example: /services
     *
     * @unauthenticated
     */
    public function start(Request $request): JsonResponse
    {
        abort_unless(ChatWidget::enabled(), 404);
        if ($request->filled('website')) {
            return response()->json(['token' => str_repeat('x', 48), 'messages' => []], 201);   // bot: fake success
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:255'],
            'message' => ['required', 'string', 'max:5000'],
            'page' => ['nullable', 'string', 'max:255'],
        ]);
        [$ticket, $token] = ChatWidget::start($data, $request);

        return response()->json(['token' => $token, 'reference' => $ticket->reference(), 'messages' => ChatWidget::messagesFor($ticket)], 201);
    }

    /**
     * Chat messages
     *
     * The visitor's messages and staff replies after the given id. The widget polls this every few seconds.
     *
     * @queryParam after integer Only messages with a higher id. Example: 0
     *
     * @unauthenticated
     */
    public function messages(Request $request): JsonResponse
    {
        $ticket = $this->ticket($request);

        return response()->json([
            'messages' => ChatWidget::messagesFor($ticket, $request->integer('after')),
            'status' => $ticket->status,
            // Resolved / closed: the widget shows "This conversation has ended" + "Start a new chat".
            'ended' => ChatWidget::ended($ticket),
        ])->header('Cache-Control', 'no-store, private');
    }

    /**
     * Send a message
     *
     * 409 when the conversation has ended (ticket resolved or closed): start a new chat instead.
     *
     * @bodyParam body string required Example: Thanks!
     *
     * @unauthenticated
     */
    public function send(Request $request): JsonResponse
    {
        $ticket = $this->ticket($request);
        if (ChatWidget::ended($ticket)) {
            return response()->json(['message' => 'This conversation has ended. Please start a new chat.', 'ended' => true], 409);
        }
        $data = $request->validate(['body' => ['required', 'string', 'max:5000']]);
        ChatWidget::post($ticket, $data['body'], $request);

        return response()->json(['messages' => ChatWidget::messagesFor($ticket, $request->integer('after'))], 201);
    }

    private function ticket(Request $request): Ticket
    {
        abort_unless(ChatWidget::enabled(), 404);
        $ticket = ChatWidget::findByToken($request->header('X-Chat-Token'));
        if ($ticket === null) {
            abort(404, 'Chat not found.');
        }

        return $ticket;
    }
}

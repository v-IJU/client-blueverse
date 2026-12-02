<?php

declare(strict_types=1);

namespace App\Modules\Tickets\Jobs;

use App\Modules\Integrations\Support\Hub\ReconnectRequired;
use App\Modules\Tickets\Models\TicketMessage;
use App\Modules\Tickets\Support\TicketMailer;
use App\Notifications\AdminAlert;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Sends one staff reply / acknowledgement. Retries twice; then the reply shows "Not sent" with the reason. */
class SendTicketMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(public int $messageId) {}

    public function handle(): void
    {
        $message = TicketMessage::query()->with(['ticket.integration', 'user', 'attachments'])->find($this->messageId);
        if (! $message || $message->delivery_status === 'sent') {
            return;
        }

        try {
            TicketMailer::send($message);
        } catch (ReconnectRequired $e) {
            $this->failWith($message, $e);   // retrying won't help until someone reconnects
            $this->fail($e);
        } catch (Throwable $e) {
            $message->forceFill(['delivery_error' => $e->getMessage()])->save();
            throw $e;
        }
    }

    public function failed(?Throwable $e): void
    {
        $message = TicketMessage::query()->with('ticket', 'user')->find($this->messageId);
        if ($message && $message->delivery_status !== 'failed') {
            $this->failWith($message, $e);
        }
    }

    private function failWith(TicketMessage $message, ?Throwable $e): void
    {
        $message->forceFill(['delivery_status' => 'failed', 'delivery_error' => $e?->getMessage() ?? 'Unknown error'])->save();
        try {
            $text = 'Reply on '.$message->ticket->reference().' was not sent: '.str($e?->getMessage() ?? '')->limit(120);
            $message->user
                ? $message->user->notify(new AdminAlert($text, route('admin.tickets.show', $message->ticket), 'bi-exclamation-triangle'))
                : AdminAlert::toAdmins($text, route('admin.tickets.show', $message->ticket), 'tickets.view', 'bi-exclamation-triangle');
        } catch (Throwable $e) {
            report($e);
        }
    }
}

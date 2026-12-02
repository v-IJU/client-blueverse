<?php

declare(strict_types=1);

namespace App\Modules\Inbox\Support;

use App\Modules\Inbox\Models\ContactMessage;
use App\Modules\Inbox\Models\Subscriber;
use App\Notifications\AdminAlert;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

use function Illuminate\Support\defer;

/**
 * Saving contact enquiries and newsletter sign-ups: shared by the website forms (Web\FormController)
 * and the Content API (Content\FormController), so both behave the same.
 */
class InboxForms
{
    /** @return array<string, array<int, string>> */
    public static function contactRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
            'subject' => ['nullable', 'string', 'max:150'],
            'message' => ['required', 'string', 'min:10', 'max:5000'],
            'page' => ['nullable', 'string', 'max:255'],
        ];
    }

    /** @param array<string, mixed> $data */
    public static function saveContact(array $data, Request $request): ContactMessage
    {
        $message = ContactMessage::query()->create($data + [
            'ip_address' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
        ]);

        AdminAlert::toAdmins("New enquiry from {$message->name}", route('admin.inbox.show', $message), 'inbox.view', 'bi-inbox');

        // Email the team after the response is sent, so the visitor never waits on SMTP.
        if ($to = setting('contact_email')) {
            defer(fn () => Mail::raw(
                "New enquiry from {$message->name} <{$message->email}>\n\n{$message->message}\n\nOpen in admin: ".route('admin.inbox.show', $message),
                fn ($m) => $m->to($to)->replyTo($message->email, $message->name)->subject('Website enquiry: '.($message->subject ?: $message->name))
            ));
        }

        return $message;
    }

    public static function subscribe(string $email, Request $request): Subscriber
    {
        $subscriber = Subscriber::query()->firstOrCreate(['email' => Str::lower($email)], ['ip_address' => $request->ip()]);

        if ($subscriber->wasRecentlyCreated) {
            AdminAlert::toAdmins("New newsletter subscriber {$subscriber->email}", route('admin.subscribers.index'), 'subscribers.view', 'bi-envelope-paper');
        }

        return $subscriber;
    }
}

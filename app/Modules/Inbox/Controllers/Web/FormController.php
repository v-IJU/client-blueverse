<?php

declare(strict_types=1);

namespace App\Modules\Inbox\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\Inbox\Support\InboxForms;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Public contact and newsletter forms. Bots are filtered by a hidden
 * "website" field (honeypot) and the throttle on the routes.
 * The same logic serves the Content API: Controllers/Content/FormController.
 */
class FormController extends Controller
{
    public function contact(Request $request): RedirectResponse
    {
        if ($request->filled('website')) {
            return back()->with('contact_sent', true); // silently drop bots
        }

        InboxForms::saveContact($request->validate(InboxForms::contactRules()), $request);

        return back()->with('contact_sent', true)->withFragment('contact');
    }

    public function subscribe(Request $request): RedirectResponse
    {
        if ($request->filled('website')) {
            return back();
        }

        $data = $request->validateWithBag('newsletter', ['email' => ['required', 'email', 'max:255']]);
        InboxForms::subscribe($data['email'], $request);

        return back()->with('success', __('Thanks for subscribing!'));
    }
}

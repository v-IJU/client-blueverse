<?php

declare(strict_types=1);

namespace App\Modules\Inbox\Controllers\Content;

use App\Http\Controllers\Controller;
use App\Modules\Inbox\Support\InboxForms;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Forms for a separate frontend. Same rules, inbox, admin alert and email as the built-in website.
 * Send a hidden empty "website" field (honeypot): bots that fill it get a fake success.
 * Limited to 5 requests a minute per visitor IP: call these from the BROWSER, not the Next.js server,
 * or forward the visitor's IP (HEADLESS.md).
 */
#[Group('Content · Forms', weight: 34)]
class FormController extends Controller
{
    /**
     * Contact form
     *
     * Saves the enquiry to Admin → Inbox, alerts the team and emails the site's contact address.
     *
     * @bodyParam name string required Example: Priya
     * @bodyParam email string required Example: priya@example.com
     * @bodyParam phone string Example: +91 98400 00000
     * @bodyParam subject string Example: Quote for a website
     * @bodyParam message string required At least 10 characters. Example: Please call me back about pricing.
     * @bodyParam page string The page the form was sent from. Example: /contact
     *
     * @response 201 {"message": "Thanks! We'll get back to you soon."}
     * @response 422 {"message": "The email field must be a valid email address.", "errors": {"email": ["…"]}}
     *
     * @unauthenticated
     */
    public function contact(Request $request): JsonResponse
    {
        $message = ['message' => __("Thanks! We'll get back to you soon.")];
        if ($request->filled('website')) {
            return response()->json($message, 201);
        }

        InboxForms::saveContact($request->validate(InboxForms::contactRules()), $request);

        return response()->json($message, 201);
    }

    /**
     * Newsletter sign-up
     *
     * Adds the email to Admin → Subscribers. Signing up twice is fine (no error, no duplicate).
     *
     * @bodyParam email string required Example: priya@example.com
     *
     * @response 201 {"message": "Thanks for subscribing!"}
     *
     * @unauthenticated
     */
    public function subscribe(Request $request): JsonResponse
    {
        $message = ['message' => __('Thanks for subscribing!')];
        if ($request->filled('website')) {
            return response()->json($message, 201);
        }

        $data = $request->validate(['email' => ['required', 'email', 'max:255']]);
        InboxForms::subscribe($data['email'], $request);

        return response()->json($message, 201);
    }
}

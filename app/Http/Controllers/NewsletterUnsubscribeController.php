<?php

namespace App\Http\Controllers;

use App\Models\NewsletterSuppression;
use App\Support\SignedLinks;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Exceptions\InvalidSignatureException;

/**
 * The unsubscribe link in every newsletter: a signed link, by GET (the reader presses it and sees
 * a page) or by POST (their mail program's own "Unsubscribe" button posts to it). Either way the
 * address and the language are read from the link itself, which the signature covers, and never
 * from what was posted.
 */
class NewsletterUnsubscribeController extends Controller
{
    public function __invoke(Request $request): Response
    {
        if (! SignedLinks::valid($request)) {
            throw new InvalidSignatureException;
        }

        $email = strtolower(trim((string) $request->query('email', '')));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            abort(404);
        }

        NewsletterSuppression::query()->updateOrCreate(
            ['email' => $email],
            ['unsubscribed_at' => now()],
        );

        // A mail program's own "Unsubscribe" button (one-click, RFC 8058): its servers post to the
        // link and read nothing back, so there is no page to show.
        if ($request->isMethod('post')) {
            return response('Unsubscribed.', 200)->header('Content-Type', 'text/plain; charset=UTF-8');
        }

        $locale = $request->query('lang') === 'ar' ? 'ar' : 'en';

        return response()->view('newsletter.unsubscribed', [
            'email' => $email,
            'locale' => $locale,
        ]);
    }
}

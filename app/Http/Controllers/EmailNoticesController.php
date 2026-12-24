<?php

namespace App\Http\Controllers;

use App\Support\Mail\AmazonNotices;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Where Amazon posts its notices about email the site sent through it, at /api/email/notices
 * (Admin → Emails → Mailbox shows the address to give Amazon): an email came back, or its reader
 * reported it as spam. No sign-in and no form token: Amazon's signature on each notice is the
 * proof, checked before anything is done (App\Support\Mail\AmazonNotices::receive).
 *
 * The answer is a status and nothing else. A refusal is 4xx, which Amazon does not try again;
 * a fault on the site's side is 5xx, which it does.
 */
class EmailNoticesController extends Controller
{
    public function __invoke(Request $request): Response
    {
        try {
            $status = AmazonNotices::receive((string) $request->getContent());
        } catch (\Throwable $e) {
            // Never the error's own words: a database error's text holds the address it was given.
            AmazonNotices::logError('An email notice from Amazon could not be taken.', $e);
            $status = 500;
        }

        return response('', $status);
    }
}

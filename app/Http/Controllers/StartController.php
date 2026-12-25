<?php

namespace App\Http\Controllers;

use Illuminate\View\View;

/**
 * A new member's first page: "What do you want to do first?", voice-overs in
 * the studio or a voice agent for their business. It only decides where they
 * start; both stay one click away (the Studio | Agents switch).
 */
class StartController extends Controller
{
    public function __invoke(): View
    {
        return view('agents.start', [
            // The dashboard for everyone, as after any sign-in: a free member has their free tries there.
            'studioUrl' => route('dashboard'),
            'agentsUrl' => route('voice-agents.create'),
        ]);
    }
}

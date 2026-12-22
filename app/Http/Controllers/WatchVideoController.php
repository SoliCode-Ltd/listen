<?php

namespace App\Http\Controllers;

use App\Support\SiteVideos;
use Illuminate\Contracts\View\View;

/**
 * The page that plays one of Listen's own films (App\Support\SiteVideos): where the picture in
 * a newsletter leads. A page of its own, kept out of search engines.
 */
class WatchVideoController extends Controller
{
    public function __invoke(string $video): View
    {
        $film = SiteVideos::find($video);
        abort_if($film === null, 404);
        $lang = app()->getLocale() === 'ar' ? 'ar' : 'en';

        return view('watch.show', [
            'film' => $film,
            'lang' => $lang,
            'arabic' => $lang === 'ar',
            'title' => SiteVideos::text($video, 'title', $lang),
            'heading' => SiteVideos::text($video, 'heading', $lang),
            'intro' => SiteVideos::text($video, 'intro', $lang),
            'button' => SiteVideos::text($video, 'button', $lang),
            'buttonUrl' => url('/'.$lang.'/'.$film['button']),
            // Said only where the page's language is not the film's.
            'spokenNote' => $film['spoken'] === $lang ? '' : (string) __('ui.watch.spoken_note.'.$film['spoken'], [], $lang),
        ]);
    }
}

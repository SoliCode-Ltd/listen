<?php

namespace App\Support;

/**
 * Listen's own short films. Each has a page that plays it (/{locale}/watch/{name},
 * App\Http\Controllers\WatchVideoController) and can be shown in a newsletter by a line with
 * only {video:name}: there it is a picture that opens the page, as mail apps play no video
 * inside an email (App\Services\Newsletter\NewsletterRenderer::videoBlock).
 *
 * The files are Listen's own and served from this site: no outside player. Their words are in
 * lang/{ar,en}/ui.php → watch.
 */
class SiteVideos
{
    /**
     * name => the film.
     *  - wide, tall: the same film cut for a wide screen and for a phone held upright, each with
     *    the picture shown before it plays.
     *  - email: the picture a newsletter shows, by language, at twice the size it is shown at.
     *    Its play button and its edge are drawn in the picture: mail apps draw nothing over one.
     *  - spoken: the language the film is in. A page or an email in another language says so.
     *  - button: where the watch page's button leads, after the language (/ar/...).
     *
     * @var array<string, array<string, mixed>>
     */
    private const VIDEOS = [
        // The «النُطق» button: members' own pronunciations (marketing/pronunciation-film).
        'pronunciation' => [
            'wide' => ['file' => 'videos/pronunciation-wide.mp4', 'poster' => 'images/videos/pronunciation-wide.jpg', 'width' => 1920, 'height' => 1080],
            'tall' => ['file' => 'videos/pronunciation-tall.mp4', 'poster' => 'images/videos/pronunciation-tall.jpg', 'width' => 1080, 'height' => 1920],
            'email' => ['ar' => 'images/videos/pronunciation-email-ar.png'],
            'email_width' => 528,
            'seconds' => 30,
            'spoken' => 'ar',
            'button' => 'dashboard#generateVoiceSection',
            'names' => ['button' => 'ui.dashboard.pron.button'],
        ],
    ];

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::VIDEOS);
    }

    /**
     * The film, or null when there is none by that name or one of its files is not on this
     * site: a page or an email then shows nothing rather than a broken picture.
     *
     * @return array<string, mixed>|null
     */
    public static function find(string $name): ?array
    {
        $film = self::VIDEOS[$name] ?? null;
        if ($film === null) {
            return null;
        }
        $files = [$film['wide']['file'], $film['wide']['poster'], $film['tall']['file'], $film['tall']['poster'], ...array_values($film['email'])];
        foreach ($files as $file) {
            if (! is_file(public_path($file))) {
                return null;
            }
        }

        return ['name' => $name] + $film;
    }

    /** The page that plays it, in that language: a full address, as an email needs. */
    public static function url(string $name, string $lang): string
    {
        return rtrim((string) config('app.url'), '/').'/'.self::lang($lang).'/watch/'.$name;
    }

    /** A file of the film with its last change in the address, so a new cut is never an old one from a cache. */
    public static function asset(string $file): string
    {
        return asset($file).'?v='.(@filemtime(public_path($file)) ?: 0);
    }

    /**
     * The film's own words (ui.watch.{name}.{key}), with the site's names for what it shows
     * (:button is the button's name in that language).
     */
    public static function text(string $name, string $key, string $lang): string
    {
        $lang = self::lang($lang);
        $fill = [];
        foreach ((self::VIDEOS[$name]['names'] ?? []) as $word => $line) {
            $fill[$word] = (string) __($line, [], $lang);
        }

        return (string) __('ui.watch.'.$name.'.'.$key, $fill, $lang);
    }

    /** For the plain-text email: "Watch the video (30 seconds)"; in a language the film is not in, "(30 seconds, in Arabic)". */
    public static function watchLabel(string $name, string $lang): string
    {
        $lang = self::lang($lang);
        $film = self::VIDEOS[$name] ?? [];
        $fill = ['seconds' => (int) ($film['seconds'] ?? 0)];
        if (($film['spoken'] ?? $lang) === $lang) {
            return (string) __('ui.watch.label', $fill, $lang);
        }

        return (string) __('ui.watch.label_other', $fill + ['language' => (string) __('ui.watch.in.'.$film['spoken'], [], $lang)], $lang);
    }

    /** The picture a newsletter shows in that language; the film's own language where it has none in it. */
    public static function emailPicture(array $film, string $lang): string
    {
        $pictures = (array) ($film['email'] ?? []);

        return (string) ($pictures[self::lang($lang)] ?? $pictures[$film['spoken'] ?? ''] ?? reset($pictures) ?: '');
    }

    private static function lang(string $lang): string
    {
        return $lang === 'ar' ? 'ar' : 'en';
    }
}

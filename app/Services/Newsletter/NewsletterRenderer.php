<?php

namespace App\Services\Newsletter;

use App\Models\Newsletter;
use App\Models\Plan;
use App\Models\User;
use App\Support\SiteFont;
use App\Support\SiteVideos;
use App\Support\Transcription\TranscriptionAccess;
use Illuminate\Support\Facades\URL;

class NewsletterRenderer
{
    /** On a line of its own in the opening or body: the apps' store badges (storeBadges()). */
    public const STORE_BADGES = '{store_badges}';

    /** On a line of its own in the opening or body: one of Listen's own films, as {video:pronunciation} (videoBlock()). */
    public const VIDEO = '/^\{video:([a-z0-9-]{1,60})\}$/';

    /** The person's plan, read once for both languages of one email. @var array<string, Plan|null> */
    private array $plans = [];

    /**
     * The emails' font: the website's own (Admin → Site Settings, App\Support\SiteFont), in
     * both languages, so an email reads like the site. Arial where a mail app loads no web
     * fonts: one by name, as Outlook does not take a family like sans-serif.
     */
    public static function fontStack(): string
    {
        return "'".SiteFont::current()."', Arial, sans-serif";
    }

    /**
     * How big the site draws the font's letters in that language (font-size-adjust): the
     * same sizes as the site wherever a mail app draws the font. Mail apps that do not know
     * the setting show the font sizes as written, as before.
     */
    public static function sizeAdjust(string $lang): float
    {
        return SiteFont::sizeAdjust($lang === 'ar' ? 'ar' : 'en');
    }

    public static function fontStylesheetUrl(): string
    {
        return SiteFont::stylesheetUrl();
    }

    /**
     * @param  array{email?: string, name?: string, name_en?: string, name_ar?: string, preview?: bool, no_greeting?: bool}  $recipient
     */
    public function html(Newsletter $newsletter, string $locale, array $recipient = [], bool $preview = false): string
    {
        $locale = $this->normalizeLocale($locale);
        $sections = $this->sections($newsletter, $locale, $recipient);
        $email = (string) ($recipient['email'] ?? '');
        $primaryLang = ($sections[0]['lang'] ?? 'en') === 'ar' ? 'ar' : 'en';

        return view('mail.newsletter', [
            'subject' => $this->subject($newsletter, $locale),
            'preheader' => $this->preheader($sections),
            'sections' => $sections,
            'unsubscribeUrlEn' => $preview ? null : $this->unsubscribeUrl($email, Newsletter::LANGUAGE_EN),
            'unsubscribeUrlAr' => $preview ? null : $this->unsubscribeUrl($email, Newsletter::LANGUAGE_AR),
            'preview' => $preview,
            'logoUrl' => asset($primaryLang === 'ar' ? 'images/email-logo-ar.png' : 'images/email-logo-en.png'),
            'logoAlt' => $primaryLang === 'ar' ? 'منصة إسمع' : 'Listen',
            'siteName' => 'listenai.studio',
        ])->render();
    }

    /**
     * @param  array{email?: string, name?: string, name_en?: string, name_ar?: string, preview?: bool, no_greeting?: bool}  $recipient
     */
    public function text(Newsletter $newsletter, string $locale, array $recipient = [], bool $preview = false): string
    {
        $locale = $this->normalizeLocale($locale);
        $sections = $this->sections($newsletter, $locale, $recipient);
        $blocks = [];

        foreach ($sections as $section) {
            $blocks[] = trim(implode("\n\n", array_filter([
                $section['headline'],
                $section['greeting'],
                implode("\n\n", array_map(fn (array $block): string => $block['text'], $section['blocks'])),
                $section['highlights'] === [] ? '' : implode("\n", array_map(
                    fn (string $line): string => '- '.$line,
                    $section['highlights']
                )),
                $section['cta_label'] !== '' && $section['cta_url'] !== ''
                    ? $section['cta_label'].': '.$section['cta_url']
                    : '',
                $section['footer'],
            ])));
        }

        $text = implode("\n\n----------\n\n", array_filter($blocks));
        if (! $preview) {
            $url = $this->unsubscribeUrl((string) ($recipient['email'] ?? ''), $locale);
            if ($url !== '') {
                $text .= "\n\nUnsubscribe: ".$url;
            }
        }

        return trim($text);
    }

    public function subject(Newsletter $newsletter, string $locale): string
    {
        $locale = $this->normalizeLocale($locale);
        // The subject is the same for everyone: only the site's own figures are filled in.
        $english = trim(strtr((string) $newsletter->subject_en, self::siteFill('en')));
        $arabic = trim(strtr((string) $newsletter->subject_ar, self::siteFill('ar')));

        if ($locale === Newsletter::LANGUAGE_AR) {
            return $arabic !== '' ? $arabic : $english;
        }

        if ($locale === Newsletter::LANGUAGE_EN) {
            return $english !== '' ? $english : $arabic;
        }

        if ($english !== '' && $arabic !== '') {
            return $english.' · '.$arabic;
        }

        return $english !== '' ? $english : $arabic;
    }

    public function unsubscribeUrl(string $email, string $locale): string
    {
        $email = strtolower(trim($email));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return '';
        }

        return URL::temporarySignedRoute('newsletter.unsubscribe', now()->addYears(2), [
            'email' => $email,
            'lang' => $locale === Newsletter::LANGUAGE_AR ? 'ar' : 'en',
        ]);
    }

    /**
     * @param  array{email?: string, name?: string, name_en?: string, name_ar?: string, preview?: bool, no_greeting?: bool}  $recipient
     * @return list<array<string, mixed>>
     */
    private function sections(Newsletter $newsletter, string $locale, array $recipient): array
    {
        $sections = [];
        foreach ($this->localeOrder($newsletter, $locale) as $lang) {
            $sections[] = $this->section($newsletter, $lang, $recipient);
        }

        return $sections;
    }

    /**
     * @return list<string>
     */
    private function localeOrder(Newsletter $newsletter, string $locale): array
    {
        if ($locale === Newsletter::LANGUAGE_AR) {
            return ['ar'];
        }

        if ($locale === Newsletter::LANGUAGE_EN) {
            return ['en'];
        }

        return $newsletter->bilingual_order === 'ar_en' ? ['ar', 'en'] : ['en', 'ar'];
    }

    /**
     * @param  array{email?: string, name?: string, name_en?: string, name_ar?: string, preview?: bool, no_greeting?: bool}  $recipient
     * @return array<string, mixed>
     */
    private function section(Newsletter $newsletter, string $lang, array $recipient): array
    {
        $name = $this->nameFor($lang, $recipient);
        $fill = $this->fillFor($newsletter, $lang, $recipient, $name);
        $arabic = $lang === 'ar';
        $intro = (string) ($arabic ? $newsletter->intro_ar : $newsletter->intro_en);
        $body = (string) ($arabic ? $newsletter->body_ar : $newsletter->body_en);
        $paragraphsText = $this->paragraphs($intro."\n\n".$body, $fill);

        return [
            'lang' => $lang,
            'dir' => $arabic ? 'rtl' : 'ltr',
            'align' => $arabic ? 'right' : 'left',
            'font' => self::fontStack(),
            'adjust' => self::sizeAdjust($lang),
            'preheader' => $this->personalize((string) ($arabic ? $newsletter->preheader_ar : $newsletter->preheader_en), $fill),
            'eyebrow' => $this->personalize((string) ($arabic ? $newsletter->eyebrow_ar : $newsletter->eyebrow_en), $fill),
            'headline' => $this->personalize((string) ($arabic ? $newsletter->headline_ar : $newsletter->headline_en), $fill),
            // "Hi Sara," with the person's first name ("Hi there," without one). The paid welcome
            // email has no greeting line; its headline greets.
            'greeting' => ! empty($recipient['no_greeting']) ? '' : ($arabic
                ? ('مرحباً'.($name !== '' ? ' '.$name : '').'،')
                : ('Hi '.($name !== '' ? $name : 'there').',')),
            'blocks' => array_merge(...array_map(fn (string $paragraph): array => $this->blocks($paragraph, $lang), $paragraphsText ?: [''])),
            'highlights' => $this->highlightLines(
                $arabic ? $newsletter->highlights_ar : $newsletter->highlights_en,
                $fill
            ),
            'cta_label' => $this->personalize((string) ($arabic ? $newsletter->cta_label_ar : $newsletter->cta_label_en), $fill),
            'cta_url' => $this->safeUrl((string) ($arabic ? $newsletter->cta_url_ar : $newsletter->cta_url_en)),
            'footer' => $this->personalize((string) ($arabic ? $newsletter->footer_ar : $newsletter->footer_en), $fill),
        ];
    }

    /**
     * One paragraph of the opening or body, as written in the admin: a line starting "## " is
     * a subheading (the lines after it a paragraph), lines that all start "- " a list, any
     * other a paragraph. **Words** between two pairs of stars are bold, and [words](https://...)
     * a link: only a full http(s) address becomes one; anything else stays as written. In the
     * plain-text version a link reads "words (https://...)".
     *
     * @return list<array{type: string, html: string, items: list<string>, text: string}>
     */
    private function blocks(string $paragraph, string $lang = 'en'): array
    {
        if (trim($paragraph) === '') {
            return [];
        }
        if (trim($paragraph) === self::STORE_BADGES) {
            return [$this->storeBadges($lang)];
        }
        if (preg_match(self::VIDEO, trim($paragraph), $film)) {
            // A film this site does not have shows nothing: its line never reaches a reader.
            return array_filter([$this->videoBlock($film[1], $lang)]);
        }
        $lines = preg_split("/\r\n|\n|\r/", $paragraph) ?: [];
        $link = '/\[([^\[\]]+)\]\((https?:\/\/[^\s()]+)\)/u';
        $bold = function (string $text) use ($link): string {
            $html = preg_replace('/\*\*(.+?)\*\*/u', '<strong style="font-weight:600;color:#16161D;">$1</strong>', e($text)) ?? e($text);

            return preg_replace_callback($link, function (array $m): string {
                $url = $this->safeUrl(html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'));

                return $url === '' ? $m[0]
                    : '<a href="'.e($url).'" style="color:#5B3FE0;font-weight:600;text-decoration:underline;">'.$m[1].'</a>';
            }, $html) ?? $html;
        };
        $plain = function (string $text) use ($link): string {
            $text = preg_replace('/\*\*(.+?)\*\*/u', '$1', $text) ?? $text;

            return preg_replace_callback($link, fn (array $m): string => $this->safeUrl($m[2]) === '' ? $m[0] : $m[1].' ('.$m[2].')', $text) ?? $text;
        };

        if (str_starts_with($lines[0] ?? '', '## ')) {
            $heading = trim(substr((string) array_shift($lines), 3));
            $rest = trim(implode("\n", $lines));

            return [['type' => 'heading', 'html' => e($plain($heading)), 'items' => [], 'text' => $plain($heading)], ...$this->blocks($rest, $lang)];
        }

        if ($lines !== [] && array_filter($lines, fn (string $line): bool => ! preg_match('/^\s*-\s+/', $line)) === []) {
            $items = array_map(fn (string $line): string => trim((string) preg_replace('/^\s*-\s+/', '', $line)), $lines);

            return [['type' => 'list', 'html' => '', 'items' => array_map($bold, $items),
                'text' => implode("\n", array_map(fn (string $item): string => '- '.$plain($item), $items))]];
        }

        return [['type' => 'paragraph', 'html' => nl2br($bold($paragraph), false), 'items' => [], 'text' => $plain($paragraph)]];
    }

    /**
     * What {name}, {plan} and {stt_minutes} become for this person: their first name, their
     * plan's name in this language and its speech to text minutes a month. A preview, or an
     * address with no plan, reads the first plan the newsletter goes to.
     *
     * @return array<string, string>
     */
    private function fillFor(Newsletter $newsletter, string $lang, array $recipient, string $name): array
    {
        $userId = (int) ($recipient['user_id'] ?? 0);
        $key = spl_object_id($newsletter).'|'.$userId;
        if (! array_key_exists($key, $this->plans)) {
            $plan = null;
            try {
                $user = $userId > 0 ? User::query()->find($userId) : null;
                $plan = $user ? TranscriptionAccess::planOf($user) : null;
                if ($plan === null && $newsletter->audience === Newsletter::AUDIENCE_PLAN && ($first = $newsletter->chosenPlanIds()[0] ?? null)) {
                    $plan = Plan::query()->find($first);
                }
            } catch (\Throwable) {
                $plan = null;
            }
            $this->plans = [$key => $plan];
        }
        $plan = $this->plans[$key];

        return [
            '{name}' => $name,
            '{plan}' => $plan ? ((string) ($plan->getLocalizedName($lang) ?: $plan->name)) : ($lang === 'ar' ? 'إسمع' : 'Listen'),
            '{stt_minutes}' => $plan ? number_format(TranscriptionAccess::monthlyMinutes($plan)) : '',
        ] + self::siteFill($lang);
    }

    /**
     * What the site's own figures become, the same for everyone, from the yearly discount set
     * in Billing when the email is written out, as what a member really saves by paying yearly
     * (Plan::yearlySavingPercent(): less than the discount itself while plans are sold with a
     * standing offer, since a year has no offer on top):
     * - {yearly_discount}: "50%";
     * - {yearly_saving}: what yearly saves, in months when that is a whole number ("6 months",
     *   "6 أشهر"), otherwise the percentage ("20%");
     * - {yearly_year_for}: "a full year for the price of 6 months" in whole months, otherwise
     *   "compared with paying every month", so the sentence stays true at any discount.
     *
     * @return array<string, string>
     */
    public static function siteFill(string $lang = 'en'): array
    {
        $arabic = $lang === 'ar';
        $percent = Plan::yearlySavingPercent();
        $saved = 12 * $percent / 100;
        $whole = $percent > 0 && abs($saved - round($saved)) < 1e-9 && $saved >= 1 && $saved <= 11;
        $months = function (int $n) use ($arabic): string {
            if (! $arabic) {
                return $n === 1 ? '1 month' : $n.' months';
            }

            return match (true) {
                $n === 1 => 'شهر واحد',
                $n === 2 => 'شهرين',
                $n <= 10 => $n.' أشهر',
                default => $n.' شهراً',
            };
        };

        return [
            '{yearly_discount}' => $percent.'%',
            '{yearly_saving}' => $whole ? $months((int) round($saved)) : $percent.'%',
            '{yearly_year_for}' => $whole
                ? ($arabic ? 'سنة كاملة بسعر '.$months(12 - (int) round($saved)) : 'a full year for the price of '.$months(12 - (int) round($saved)))
                : ($arabic ? 'مقارنةً بالدفع الشهري' : 'compared with paying every month'),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $sections
     */
    private function preheader(array $sections): string
    {
        $parts = [];
        foreach ($sections as $section) {
            $preheader = trim((string) ($section['preheader'] ?? ''));
            if ($preheader !== '') {
                $parts[] = $preheader;
            }
        }

        return implode(' ', $parts);
    }

    /**
     * @return list<string>
     */
    private function paragraphs(string $text, array $fill): array
    {
        $text = trim($this->personalize($text, $fill));
        if ($text === '') {
            return [];
        }

        $chunks = preg_split("/\r\n|\n|\r/", $text) ?: [];
        $paragraphs = [];
        $buffer = [];
        $flush = function () use (&$buffer, &$paragraphs): void {
            $paragraph = trim(implode("\n", $buffer));
            if ($paragraph !== '') {
                $paragraphs[] = $paragraph;
            }
            $buffer = [];
        };

        foreach ($chunks as $line) {
            if (trim($line) === '') {
                $flush();

                continue;
            }
            $buffer[] = rtrim($line);
        }
        $flush();

        return $paragraphs;
    }

    /**
     * @return list<string>
     */
    private function highlightLines(mixed $highlights, array $fill): array
    {
        if (! is_array($highlights)) {
            return [];
        }

        $lines = [];
        foreach ($highlights as $item) {
            $text = is_array($item) ? (string) ($item['text'] ?? '') : (string) $item;
            $text = trim($this->personalize($text, $fill));
            if ($text !== '') {
                $lines[] = $text;
            }
        }

        return $lines;
    }

    /**
     * @param  array{name?: string, name_en?: string, name_ar?: string, preview?: bool}  $recipient
     */
    private function nameFor(string $lang, array $recipient): string
    {
        if (! empty($recipient['preview'])) {
            return $lang === 'ar'
                ? (string) ($recipient['name_ar'] ?? 'أحمد')
                : (string) ($recipient['name_en'] ?? 'Alex');
        }

        $name = trim((string) ($recipient['name'] ?? ''));
        if ($name === '') {
            return '';
        }

        $parts = preg_split('/\s+/u', $name) ?: [];

        return $parts[0] ?? $name;
    }

    /** @param  array<string, string>  $fill */
    /**
     * The apps' store badges, as in the site's footer (CLAUDE.md: the owner approved them in
     * newsletters too): the stores' own pictures, unchanged and in this language, Google Play's
     * first, each leading to the app's page through the site's short links (/android, /ios).
     * Pictures, not SVG: Gmail and Outlook show no SVG. Google's carries its own clear space,
     * so Apple's is drawn smaller to look the same height.
     *
     * @return array{type: string, html: string, items: list<string>, text: string, badges: list<array{url: string, src: string, alt: string, width: int, height: int}>}
     */
    private function storeBadges(string $lang): array
    {
        $lang = $lang === 'ar' ? 'ar' : 'en';
        $base = rtrim((string) config('app.url'), '/');
        $badges = [
            ['url' => $base.'/android', 'src' => asset('images/partners/google-play-badge-'.$lang.'.png'), 'alt' => (string) __('ui.footer.play_badge', [], $lang), 'width' => 160, 'height' => 62],
            ['url' => $base.'/ios', 'src' => asset('images/partners/app-store-badge-'.$lang.'.png'), 'alt' => (string) __('ui.footer.app_store_badge', [], $lang), 'width' => 129, 'height' => 43],
        ];
        $text = $lang === 'ar'
            ? "الأندرويد: {$base}/android\nالآيفون: {$base}/ios"
            : "Android: {$base}/android\niPhone: {$base}/ios";

        return ['type' => 'badges', 'html' => '', 'items' => [], 'text' => $text, 'badges' => $badges];
    }

    /**
     * One of Listen's own films (App\Support\SiteVideos), as a picture that opens it on the site: mail
     * apps play no video inside an email, and a film is too heavy to send to every member. The
     * picture carries its own play button and is the link: no words under it. Where a mail app
     * shows no pictures, the picture's description stands in its place and is the link. The
     * plain-text email has the link in words; in a language the film is not in, they say which
     * language it is in.
     *
     * @return array{type: string, html: string, items: list<string>, text: string, video: array{url: string, src: string, alt: string, width: int}}|null
     */
    private function videoBlock(string $name, string $lang): ?array
    {
        $lang = $lang === 'ar' ? 'ar' : 'en';
        $film = SiteVideos::find($name);
        if ($film === null) {
            return null;
        }
        $url = SiteVideos::url($name, $lang);

        return ['type' => 'video', 'html' => '', 'items' => [], 'text' => SiteVideos::watchLabel($name, $lang).': '.$url, 'video' => [
            'url' => $url,
            'src' => SiteVideos::asset(SiteVideos::emailPicture($film, $lang)),
            'alt' => SiteVideos::text($name, 'alt', $lang),
            'width' => (int) $film['email_width'],
        ]];
    }

    private function personalize(string $text, array $fill): string
    {
        $replaced = strtr($text, $fill);

        return preg_replace('/[ \t]{2,}/', ' ', $replaced) ?? $replaced;
    }

    private function safeUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }

        if (! filter_var($url, FILTER_VALIDATE_URL)) {
            return '';
        }

        if (! preg_match('/^https?:\/\//i', $url)) {
            return '';
        }

        return $url;
    }

    private function normalizeLocale(string $locale): string
    {
        return in_array($locale, [
            Newsletter::LANGUAGE_EN,
            Newsletter::LANGUAGE_AR,
            Newsletter::LANGUAGE_BOTH,
        ], true) ? $locale : Newsletter::LANGUAGE_EN;
    }
}

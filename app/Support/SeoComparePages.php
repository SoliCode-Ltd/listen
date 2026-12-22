<?php

namespace App\Support;

use App\Models\Plan;
use Illuminate\Support\Carbon;

/**
 * One page that sets Listen's plans beside another company's, for people who search for an
 * alternative to it by name. The owner allowed that company's name on this one page only
 * (CLAUDE.md, 8 December 2026): plain text, no logo, facts only.
 *
 * Listen's side is read from the plans on sale, so it always agrees with the pricing page.
 * The other side is the block of constants below, copied from that company's own pricing page
 * on CHECKED_ON. Its prices can change, so the page takes itself down FRESH_DAYS after that
 * date: read their page again, correct OTHER_PLANS and move CHECKED_ON to bring it back.
 */
final class SeoComparePages
{
    public const PAGE = 'compare_elevenlabs';

    public const SLUG = 'elevenlabs-alternative';

    public const OTHER = 'ElevenLabs';

    /** Where the other side's figures were read, and the day they were read. */
    public const SOURCE = 'elevenlabs.io/pricing';

    public const CHECKED_ON = '2026-12-08';

    public const FRESH_DAYS = 45;

    /**
     * Their website plans: the regular price of a month paid monthly, in US dollars before tax,
     * and the "Minutes included" their pricing page lists (it writes them with "~"). First-month
     * offers are left out, as Listen's are.
     *
     * @var array<int, array{name: string, price: int, minutes: int}>
     */
    public const OTHER_PLANS = [
        ['name' => 'Starter', 'price' => 6, 'minutes' => 30],
        ['name' => 'Creator', 'price' => 22, 'minutes' => 121],
        ['name' => 'Pro', 'price' => 99, 'minutes' => 600],
        ['name' => 'Scale', 'price' => 299, 'minutes' => 1800],
        ['name' => 'Business', 'price' => 990, 'minutes' => 6000],
    ];

    /** Shown only while the other side's figures are recent and Listen has plans to set beside them. */
    public static function available(): bool
    {
        return self::fresh() && self::listenPlans('en') !== [];
    }

    /** The other side's figures were read within FRESH_DAYS (asked on every page: no database). */
    public static function fresh(): bool
    {
        return now()->startOfDay()->lte(Carbon::parse(self::CHECKED_ON)->addDays(self::FRESH_DAYS));
    }

    /**
     * Page definitions for SeoHelper::pageDefinitions().
     *
     * @return array<string, array<string, mixed>>
     */
    public static function pageDefinitions(string $robots): array
    {
        $available = self::fresh();

        return [self::PAGE => [
            'label' => 'Price comparison',
            'title' => self::title('en'),
            'description' => self::description('en'),
            'robots' => $available ? $robots : 'noindex, follow',
            'path' => '/'.self::SLUG,
            'localized' => true,
            'indexable' => $available,
            'generated' => true,
            'sitemap_priority' => 0.7,
            'sitemap_change_frequency' => 'monthly',
        ]];
    }

    public static function title(string $locale): string
    {
        return $locale === 'ar'
            ? 'بديل '.self::OTHER.' بالعربية: مقارنة الأسعار والدقائق'
            : self::OTHER.' Alternative for Arabic: Prices and Minutes Compared';
    }

    public static function description(string $locale): string
    {
        return $locale === 'ar'
            ? 'أسعار إسمع و '.self::OTHER.' الشهرية وعدد الدقائق في كل باقة جنباً إلى جنب، مع مصدر كل رقم وتاريخه. إسمع يتحدث '.StudioFacts::arabicDialects().' لهجة عربية.'
            : 'Listen and '.self::OTHER.' monthly prices and the minutes in every plan, side by side, with the source and date of each number. Listen speaks '.StudioFacts::arabicDialects().' Arabic dialects.';
    }

    /**
     * Listen's monthly plans on sale: the price a new member pays today and the voice minutes.
     *
     * @return array<int, array{name: string, cents: int, minutes: int}>
     */
    public static function listenPlans(string $locale): array
    {
        $rows = [];
        $plans = Plan::query()->where('is_active', true)->where('price_cents', '>', 0)->orderBy('price_cents')->get();
        foreach ($plans as $plan) {
            $minutes = Credits::minutesFor((int) $plan->monthly_chars);
            $cents = (int) $plan->getEffectivePriceCents();
            if ($plan->isPack() || $minutes < 1 || $cents < 1) {
                continue;
            }
            $rows[] = ['name' => (string) $plan->getLocalizedName($locale), 'cents' => $cents, 'minutes' => $minutes];
        }

        return $rows;
    }

    /**
     * The plans that cost the same in both lists, with how many times the minutes Listen gives.
     *
     * @param  array<int, array{name: string, cents: int, minutes: int}>  $listen
     * @return array<int, array{price: int, listen: array<string, mixed>, other: array<string, mixed>, times: float}>
     */
    public static function pairs(array $listen): array
    {
        $pairs = [];
        foreach (self::OTHER_PLANS as $other) {
            foreach ($listen as $mine) {
                if ($mine['cents'] === $other['price'] * 100) {
                    $pairs[] = [
                        'price' => $other['price'],
                        'listen' => $mine,
                        'other' => $other,
                        'times' => round($mine['minutes'] / max(1, $other['minutes']), 1),
                    ];
                }
            }
        }

        return $pairs;
    }

    /** "$22" or "$7.14": whole dollars without cents. */
    public static function money(int $cents): string
    {
        return '$'.($cents % 100 === 0 ? number_format(intdiv($cents, 100)) : number_format($cents / 100, 2));
    }

    /** The price of one minute, to the cent. */
    public static function perMinute(int $cents, int $minutes): string
    {
        return '$'.number_format($cents / 100 / max(1, $minutes), 2);
    }

    /** "2.5" or "3": one decimal only when it says something. */
    public static function times(float $times): string
    {
        return rtrim(rtrim(number_format($times, 1), '0'), '.');
    }

    public static function checkedOn(string $locale): string
    {
        $date = Carbon::parse(self::CHECKED_ON);

        return $locale === 'ar'
            ? $date->day.' '.['يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', 'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر'][$date->month - 1].' '.$date->year
            : $date->format('j F Y');
    }

    /**
     * The page's words and figures.
     *
     * @return array<string, mixed>
     */
    public static function content(string $locale): array
    {
        $ar = $locale === 'ar';
        $other = self::OTHER;
        $listen = self::listenPlans($locale);
        $pairs = self::pairs($listen);
        $date = self::checkedOn($locale);
        $dialects = StudioFacts::arabicDialects();
        $countries = StudioFacts::arabicCountries();
        $accents = StudioFacts::englishAccents();
        $emotions = StudioFacts::emotions();
        $styles = StudioFacts::styles();

        // "300 minutes against about 121, and 1,500 against about 600".
        $pairWords = array_map(fn (array $pair): string => $ar
            ? number_format($pair['listen']['minutes']).' دقيقة مقابل نحو '.number_format($pair['other']['minutes'])
            : number_format($pair['listen']['minutes']).' minutes against about '.number_format($pair['other']['minutes']), $pairs);
        $pairSentence = implode($ar ? '، و' : ', and ', $pairWords);
        $from = $pairs !== [] ? '$'.$pairs[0]['price'] : '';
        // The smallest plan of each list, said plainly: there the two are close.
        $small = $listen[0] ?? null;
        $otherSmall = self::OTHER_PLANS[0];
        $smallSentence = $small === null ? '' : ($ar
            ? 'في أصغر باقتين الفرق صغير: '.$small['name'].' في إسمع بـ'.self::money($small['cents']).' لـ'.number_format($small['minutes']).' دقيقة، و '.$otherSmall['name'].' في '.$other.' بـ$'.$otherSmall['price'].' لنحو '.number_format($otherSmall['minutes']).' دقيقة.'
            : 'On the smallest plans the two are close: '.$small['name'].' on Listen is '.self::money($small['cents']).' for '.number_format($small['minutes']).' minutes, and '.$otherSmall['name'].' on '.$other.' is $'.$otherSmall['price'].' for about '.number_format($otherSmall['minutes']).'.');

        $basis = $ar
            ? 'أرقام '.$other.': السعر العادي للشهر عند الدفع شهرياً و«الدقائق المتضمَّنة» كما في صفحة الأسعار '.self::SOURCE.' بتاريخ '.$date.'، لباقات الموقع، بالدولار الأمريكي قبل الضريبة. أرقام إسمع: ما يدفعه المشترك الجديد اليوم شهرياً بالدولار الأمريكي. عروض الشهر الأول غير محسوبة في الجهتين. إسمع ليس تابعاً لـ'.$other.' ولا مرتبطاً به.'
            : $other.' figures: the regular price of a month paid monthly and the "Minutes included" listed on '.self::SOURCE.' on '.$date.', for its website plans, in US dollars before tax. Listen figures: what a new member pays for a month today, in US dollars. First-month offers are left out on both sides. Listen is not affiliated with '.$other.'.';

        return [
            'h1' => $ar ? 'إسمع و '.$other.': ماذا تشتري بالسعر نفسه' : 'Listen and '.$other.': what the same price buys',
            'intro' => $pairs !== []
                ? ($ar
                    ? 'بالسعر الشهري نفسه تحصل في إسمع على دقائق صوت أكثر ابتداءً من '.$from.': '.$pairSentence.'. هذه قائمتا الأسعار جنباً إلى جنب، مع مصدر كل رقم.'
                    : 'For the same monthly price, Listen includes more minutes of voice from '.$from.' up: '.$pairSentence.'. Here are both price lists side by side, with where each number comes from.')
                : ($ar
                    ? 'قائمتا الأسعار الشهرية جنباً إلى جنب: السعر والدقائق وسعر الدقيقة في كل باقة، مع مصدر كل رقم.'
                    : 'Both monthly price lists side by side: the price, the minutes and the price of a minute in every plan, with where each number comes from.'),
            'cta_primary' => $ar ? 'أنشئ حسابك' : 'Create your account',
            'facts' => $ar
                ? [[$dialects, 'لهجة عربية'], [$accents, 'لكنة إنجليزية'], [StudioFacts::voices(), 'صوتاً'], [$emotions, 'شعوراً']]
                : [[$dialects, 'Arabic dialects'], [$accents, 'English accents'], [StudioFacts::voices(), 'voices'], [$emotions, 'emotions']],
            'listen' => $listen,
            'pairs' => $pairs,
            'pairs_title' => $ar ? 'السعر نفسه، جنباً إلى جنب' : 'The same price, side by side',
            'pairs_intro' => $ar ? 'الباقات التي يتساوى سعرها الشهري في القائمتين.' : 'The plans that cost the same each month in both lists.',
            'tables_title' => $ar ? 'كل الباقات' : 'Every plan',
            'tables_intro' => $ar ? 'السعر الشهري والدقائق وسعر الدقيقة الواحدة.' : 'The monthly price, the minutes and what one minute costs.',
            'small' => $smallSentence,
            'basis' => $basis,
            'highlights_title' => $ar ? 'ما الذي صُمم له إسمع' : 'What Listen is built for',
            'highlights_intro' => $ar ? 'أرقام من الاستوديو نفسه.' : 'Numbers from the studio itself.',
            'highlights' => $ar ? [
                ['title' => $dialects.' لهجة عربية من '.$countries.' دولة، والفصحى', 'body' => 'اختر اللهجة باسمها، سعودية أو مصرية أو كويتية أو مغربية، فيتحدث بها الصوت.'],
                ['title' => $emotions.' شعوراً و'.$styles.' أسلوب أداء', 'body' => 'واكتب الضحكة والهمسة والتنهيدة داخل النص، فيؤديها الصوت في مكانها.'],
                ['title' => $accents.' لكنة إنجليزية', 'body' => 'للمحتوى الذي يجمع العربية والإنجليزية في حساب واحد.'],
                ['title' => 'استوديو عربي', 'body' => 'واجهة عربية من اليمين إلى اليسار، وأسعار بالعملة المحلية في كثير من الدول العربية.'],
            ] : [
                ['title' => $dialects.' Arabic dialects from '.$countries.' countries, plus Fusha', 'body' => 'Choose the dialect by name, Saudi, Egyptian, Kuwaiti or Moroccan, and the voice speaks it.'],
                ['title' => $emotions.' emotions and '.$styles.' performance styles', 'body' => 'And write the laugh, the whisper and the sigh into the text: the voice performs each in its place.'],
                ['title' => $accents.' English accents', 'body' => 'For work that mixes Arabic and English in one account.'],
                ['title' => 'An Arabic studio', 'body' => 'The studio reads right to left in Arabic, and prices are shown in local currency in many Arab countries.'],
            ],
            'faq_title' => $ar ? 'الأسئلة الشائعة' : 'Frequently asked questions',
            'faqs' => array_values(array_filter([
                $pairs === [] ? null : [
                    'question' => $ar ? 'هل إسمع أرخص من '.$other.'؟' : 'Is Listen cheaper than '.$other.'?',
                    'answer' => ($ar
                        ? 'بالسعر الشهري نفسه يتضمن إسمع دقائق أكثر ابتداءً من '.$from.': '.$pairSentence.'. '
                        : 'For the same monthly price, Listen includes more minutes from '.$from.' up: '.$pairSentence.'. ').$smallSentence,
                ],
                [
                    'question' => $ar ? 'من أين أرقام '.$other.'؟' : 'Where do the '.$other.' numbers come from?',
                    'answer' => $basis,
                ],
                [
                    'question' => $ar ? 'هل يتحدث إسمع اللهجات العربية؟' : 'Does Listen speak Arabic dialects?',
                    'answer' => $ar
                        ? 'نعم: '.$dialects.' لهجة عربية من '.$countries.' دولة والفصحى، و'.$accents.' لكنة إنجليزية. تختار اللهجة باسمها لكل تسجيل.'
                        : 'Yes: '.$dialects.' Arabic dialects from '.$countries.' countries plus Fusha, and '.$accents.' English accents. You choose the dialect by name for each recording.',
                ],
            ])),
            'cta_title' => $ar ? 'جرّبه بلهجتك' : 'Try it in your dialect',
            'cta_body' => $ar ? 'أنشئ حسابك، واختر اللهجة والصوت، واكتب نصك.' : 'Create your account, choose the dialect and the voice, and write your script.',
        ];
    }
}

<?php

namespace App\Console\Commands;

use App\Support\LiveServer;
use App\Support\PageCopies;
use App\Support\SeoHelper;
use App\Support\SeoWhatsAppPage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;

/**
 * Keeps the public site in step with whether members can connect a WhatsApp number
 * (SeoWhatsAppPage::available). The pages ask that themselves on every request; this looks after
 * what is kept between requests, each time the answer changes, either way:
 *
 * - the kept sitemap and the kept copies of the public pages are let go, so neither goes on
 *   showing the old answer. A setting saved in the admin already does this; the two sign-up
 *   keys in the server's settings (.env) do not, and they open and close it as well;
 * - the IndexNow search engines are told about the WhatsApp page and the pages that gained or
 *   lost a WhatsApp line (home, voice agents, pricing), in English and Arabic: once per change,
 *   and only from the live site. Google reads the sitemap instead (Search Console).
 *
 * Run every few minutes (routes/console.php). Until the first opening it does nothing at all.
 */
class AnnounceWhatsAppPagesCommand extends Command
{
    /** In the app cache: the last answer this command acted on ('open' or 'closed'). */
    public const STATE = 'seo.whatsapp_pages_state';

    public const OPEN = 'open';

    public const CLOSED = 'closed';

    protected $signature = 'seo:announce-whatsapp';

    protected $description = 'When members can (or can no longer) connect a WhatsApp number: refresh the sitemap and page copies, and tell IndexNow (live site only).';

    public function handle(): int
    {
        $now = SeoWhatsAppPage::available() ? self::OPEN : self::CLOSED;
        // Never opened yet reads as closed: nothing to refresh, nothing to announce.
        $before = Cache::get(self::STATE) === self::OPEN ? self::OPEN : self::CLOSED;
        if ($now === $before) {
            return self::SUCCESS;
        }

        Cache::forget(SeoHelper::SITEMAP_CACHE);
        PageCopies::forget();

        if (! LiveServer::allowsCustomerActions()) {
            Cache::forever(self::STATE, $now);
            LiveServer::skipped('IndexNow announcement of the WhatsApp pages', ['now' => $now]);
            $this->info('The WhatsApp pages are now '.$now.'. Not announced: this is not the live site.');

            return self::SUCCESS;
        }

        $urls = [];
        foreach (['en', 'ar'] as $locale) {
            foreach ([SeoWhatsAppPage::PAGE, 'home', 'agents_landing', 'pricing'] as $page) {
                $urls[] = SeoHelper::pageUrl($page, $locale);
            }
        }
        $code = Artisan::call('seo:indexnow', ['--url' => array_values(array_unique(array_filter($urls)))]);
        $output = trim(Artisan::output());
        if ($code !== self::SUCCESS) {
            // The state is left as it was, so the next run tries again.
            $this->error($output);

            return self::FAILURE;
        }
        Cache::forever(self::STATE, $now);
        $this->info('The WhatsApp pages are now '.$now.'. '.$output);

        return self::SUCCESS;
    }
}

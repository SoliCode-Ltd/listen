<?php

namespace App\Console\Commands;

use App\Models\SiteSetting;
use App\Support\PageCopies;
use Illuminate\Console\Command;

/**
 * The server's copies of the public pages (App\Support\PageCopies): switch them on or off,
 * clear them (the deploy does, last), or say whether they are on. The same switch as the
 * admin's SEO Settings → Fast public pages.
 */
class PageCopiesCommand extends Command
{
    protected $signature = 'pages:copies {action=status : on, off, clear or status}';

    protected $description = 'The server\'s copies of the public pages: on, off, clear or status';

    public function handle(): int
    {
        $action = (string) $this->argument('action');

        switch ($action) {
            case 'on':
            case 'off':
                SiteSetting::set(PageCopies::ENABLED, $action === 'on' ? '1' : '0', 'seo');
                SiteSetting::flushGroupCache('seo');
                PageCopies::forget();
                break;
            case 'clear':
                PageCopies::forget();
                $this->info('Page copies cleared.');

                return self::SUCCESS;
            case 'status':
                break;
            default:
                $this->error('Say on, off, clear or status.');

                return self::FAILURE;
        }

        $this->info('Page copies: '.(PageCopies::enabled() ? 'on' : 'off').'.');

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Support\Billing\AdsAtAGlance;
use App\Support\Billing\MetaAdSpend;
use Illuminate\Console\Command;

/**
 * Facebook and Instagram ad cost that arrives by itself: asks the ad account for
 * its cost and keeps it as spending (MetaAdSpend, Billing → Spending → "Automatic
 * Facebook ads spend"). Does nothing until a key is kept there. A failure is kept
 * for that page to show; it never stops the schedule.
 */
class MetaAdSpendCommand extends Command
{
    protected $signature = 'listen:meta-ad-spend';

    protected $description = 'Ask the Facebook ad account for its cost and keep it as spending';

    public function handle(MetaAdSpend $spend): int
    {
        $result = $spend->sync();
        if ($result === null) {
            return self::SUCCESS;
        }
        if (isset($result['failed'])) {
            $this->warn('Not read: '.$result['failed']);

            return self::SUCCESS;
        }
        $this->info(sprintf('Facebook ad cost, %s to %s: %d campaign days, %s (%d written, %d removed).', $result['from'], $result['to'],
            $result['kept'], AdsAtAGlance::amount($result['total_minor'] / 100, $result['currency']), $result['changed'], $result['removed']));

        return self::SUCCESS;
    }
}

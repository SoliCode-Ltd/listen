<?php

namespace App\Filament\Widgets;

use App\Support\Billing\AdsAtAGlance;
use Filament\Widgets\Widget;
use Livewire\Attributes\On;

/**
 * Billing → Spending, above the list: each ad network's cost in a period beside the new members and
 * new paying members the site itself counted from it (App\Support\Billing\AdsAtAGlance).
 */
class YourAds extends Widget
{
    protected static bool $isDiscovered = false;

    protected string $view = 'filament.widgets.your-ads';

    protected int|string|array $columnSpan = 'full';

    public string $period = 'week';

    public const CHANGED = 'your-ads-changed';

    public function show(string $period): void
    {
        $this->period = isset(AdsAtAGlance::PERIODS[$period]) ? $period : 'week';
    }

    /** An ad network's cost changed on the page above (a key saved or thrown away): the boxes are worked out again. */
    #[On(self::CHANGED)]
    public function again(): void {}

    protected function getViewData(): array
    {
        return ['periods' => AdsAtAGlance::PERIODS, 'period' => $this->period] + app(AdsAtAGlance::class)->figures($this->period);
    }
}

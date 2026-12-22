<?php

namespace App\Filament\Widgets;

use App\Support\Ratings\ListenRatings;
use Filament\Notifications\Notification;
use Filament\Widgets\Widget;

/**
 * Content → Listen ratings, above the list: the figures, how members rated, where the home
 * page's section stands, and the owner's switches (App\Support\Ratings\ListenRatings). Each
 * switch takes effect at once.
 */
class ListenRatingPanel extends Widget
{
    protected static bool $isDiscovered = false;

    protected string $view = 'filament.widgets.listen-rating-panel';

    protected int|string|array $columnSpan = 'full';

    public int $minimum = ListenRatings::DEFAULT_MINIMUM;

    public function mount(): void
    {
        $this->minimum = ListenRatings::minimum();
    }

    /** One of the three on/off switches. */
    public function flip(string $switch): void
    {
        $key = match ($switch) {
            'enabled' => ListenRatings::ENABLED,
            'ask' => ListenRatings::ASK,
            'home' => ListenRatings::HOME,
            default => null,
        };
        if ($key === null || ! auth()->user()?->is_admin) {
            return;
        }
        $now = match ($switch) {
            'enabled' => ListenRatings::enabled(),
            'ask' => ListenRatings::asks(),
            default => ListenRatings::homeSwitch(),
        };
        // "Ask" reads off while everything is off: switching it then means on.
        if ($switch === 'ask' && ! ListenRatings::enabled()) {
            return;
        }
        ListenRatings::set($key, ! $now);
        Notification::make()->title('Saved')->success()->send();
    }

    public function saveMinimum(): void
    {
        if (! auth()->user()?->is_admin) {
            return;
        }
        $this->minimum = max(1, min(100000, (int) $this->minimum));
        ListenRatings::set(ListenRatings::MINIMUM, $this->minimum);
        Notification::make()->title('Saved')->success()->send();
    }

    protected function getViewData(): array
    {
        $stats = ListenRatings::stats();
        $home = ListenRatings::homeStatus();

        return [
            'stats' => $stats,
            'home' => $home,
            'enabled' => ListenRatings::enabled(),
            'asks' => ListenRatings::asks(),
            'homeSwitch' => ListenRatings::homeSwitch(),
            'week' => ListenRatings::ready() ? ListenRatings::counted()->where('rated_at', '>=', now()->subDays(7))->count() : 0,
            'asked' => ListenRatings::ready() ? \App\Models\ListenRating::query()->where('asked_times', '>', 0)->count() : 0,
            'answered' => ListenRatings::ready() ? \App\Models\ListenRating::query()->rated()->count() : 0,
        ];
    }
}

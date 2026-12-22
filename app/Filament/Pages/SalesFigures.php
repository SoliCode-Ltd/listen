<?php

namespace App\Filament\Pages;

use App\Support\Billing\SalesFiguresReport;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Url;

/**
 * Billing → Sign-up and sales figures: the totals an ads review asks for, read from the site's own
 * database (App\Support\Billing\SalesFiguresReport), ending on a chosen day: new accounts per day
 * and by country, the path from sign-up to a first payment, paid orders by country, where members
 * came from, what a payer is worth, use and cost, and a daily table. Totals only, as plain text
 * the owner can read here, copy, or download. Only admins see it; it only reads.
 */
class SalesFigures extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-table-cells';

    protected static string|\UnitEnum|null $navigationGroup = 'Billing';

    // After Income and Profit in the Billing menu.
    protected static ?int $navigationSort = 7;

    protected static ?string $title = 'Sign-up and sales figures';

    protected static ?string $slug = 'sales-figures';

    protected string $view = 'filament.pages.sales-figures';

    /** The report's last day, a Cairo day (Y-m-d). */
    #[Url]
    public ?string $to = null;

    public function mount(): void
    {
        $this->to = self::day($this->to);
    }

    public function updatedTo(): void
    {
        $this->to = self::day($this->to);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('download')
                ->label('Download as text')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->tooltip('The same lines as a text file.')
                ->action(fn () => response()->streamDownload(
                    fn () => print ($this->text()),
                    'listen-sales-figures-to-'.self::day($this->to).'.txt',
                    ['Content-Type' => 'text/plain; charset=UTF-8']
                )),
        ];
    }

    protected function getViewData(): array
    {
        return [
            'text' => $this->text(),
            'today' => Carbon::now(SalesFiguresReport::ZONE)->toDateString(),
        ];
    }

    private function text(): string
    {
        return implode("\n", SalesFiguresReport::lines(self::day($this->to)));
    }

    /** A real day no later than today (Cairo); anything else is today. */
    private static function day(?string $day): string
    {
        $today = Carbon::now(SalesFiguresReport::ZONE)->toDateString();
        if (! is_string($day) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) !== 1) {
            return $today;
        }
        [$y, $m, $d] = array_map('intval', explode('-', $day));

        return checkdate($m, $d, $y) && $day <= $today && $day >= '2024-01-01' ? $day : $today;
    }
}

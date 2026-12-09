<?php

namespace App\Filament\Resources\ExpenseResource\Pages;

use App\Filament\Pages\Profit;
use App\Filament\Resources\ExpenseResource;
use App\Support\Billing\AdSpendFeed;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Carbon;

class ListExpenses extends ListRecords
{
    protected static string $resource = ExpenseResource::class;

    protected static ?string $title = 'Spending';

    public function getSubheading(): ?string
    {
        $last = AdSpendFeed::lastReceived();
        $ads = $last === null
            ? 'Advertising cost is not arriving by itself yet: "Automatic Google Ads spend" sets it up.'
            : 'Advertising cost last arrived by itself '.Carbon::parse($last['at'])->diffForHumans().', up to '.Carbon::parse($last['to'])->format('j F Y').'.';

        return 'Everything the business pays for, so each month\'s profit can be worked out. '.$ads;
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Add spending'),
            Action::make('profit')
                ->label('Profit by month')
                ->icon('heroicon-o-scale')
                ->color('gray')
                ->url(fn (): string => Profit::getUrl()),
            Action::make('adSpend')
                ->label('Automatic Google Ads spend')
                ->icon('heroicon-o-arrow-path')
                ->color('gray')
                ->modalHeading('Automatic Google Ads spend')
                ->modalDescription('A small script inside the Google Ads account sends each day\'s cost here. In Google Ads: Tools, Bulk actions, Scripts, the plus button, New script. Paste all of the script below, press Authorise, then Run once, and set its frequency to Daily. Its first run fills in every month since the account started; each later run corrects whatever Google has corrected. It only reads cost and sends it here; it changes nothing in the account.')
                ->modalWidth('4xl')
                ->fillForm(fn (): array => [
                    'endpoint' => AdSpendFeed::endpoint(),
                    'script' => AdSpendFeed::script(),
                ])
                ->schema([
                    TextInput::make('endpoint')
                        ->label('Where it sends')
                        ->readOnly(),
                    Textarea::make('script')
                        ->label('The script to paste')
                        ->rows(16)
                        ->readOnly()
                        ->extraInputAttributes(['class' => 'font-mono text-xs', 'dir' => 'ltr', 'onclick' => 'this.select()'])
                        ->helperText('It holds this site\'s secret: keep it to the Google Ads account. The cost is what Google Ads reports for the clicks; a tax or fee added on the invoice is not in it.'),
                ])
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Close')
                ->extraModalFooterActions([
                    Action::make('renewAdSpendSecret')
                        ->label('Make a new secret')
                        ->color('danger')
                        ->requiresConfirmation()
                        ->modalDescription('The script now in the Google Ads account stops being accepted until it is pasted again from here.')
                        ->action(function (): void {
                            AdSpendFeed::renewToken();
                            Notification::make()->title('A new secret was made. Open this again and paste the new script into Google Ads.')->success()->send();
                        })
                        ->cancelParentActions(),
                ]),
        ];
    }
}

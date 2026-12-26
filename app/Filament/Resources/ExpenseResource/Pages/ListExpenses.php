<?php

namespace App\Filament\Resources\ExpenseResource\Pages;

use App\Filament\Pages\Profit;
use App\Filament\Resources\ExpenseResource;
use App\Filament\Widgets\YourAds;
use App\Support\Billing\AdsConversionsLink;
use App\Support\Billing\AdSpendFeed;
use App\Support\Billing\GoogleCloudBilling;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;
use InvalidArgumentException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use RuntimeException;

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

    protected function getHeaderWidgets(): array
    {
        return [YourAds::class];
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
            Action::make('adsConversionsLinks')
                ->label('Google Ads sales links')
                ->icon('heroicon-o-link')
                ->color('gray')
                ->modalHeading('Google Ads sales links')
                ->modalDescription('Google Ads can fetch the paid sales that came from an ad click by itself, every day, from the two secret addresses below. They give the same two files as the "Export purchases for Google Ads" and "Export paid trials for Google Ads" buttons, so nobody has to upload them by hand.')
                ->modalWidth('4xl')
                ->fillForm(fn (): array => [
                    'purchases' => AdsConversionsLink::url(AdsConversionsLink::PURCHASES),
                    'trials' => AdsConversionsLink::url(AdsConversionsLink::TRIALS),
                ])
                ->schema([
                    Placeholder::make('steps')
                        ->label('In Google Ads')
                        ->content(new HtmlString(
                            '1. Open Goals, Conversions, Uploads, then Schedules.<br>'
                            .'2. Add a schedule: choose HTTPS as the source and paste the first address below. If it asks for a user name and a password, type any word in each: the address itself is the key.<br>'
                            .'3. Set it to run every day and save. Then add a second schedule the same way for the second address.'
                        )),
                    TextInput::make('purchases')
                        ->label('Purchases: card plans and approved payments by hand')
                        ->readOnly()
                        ->copyable()
                        ->extraInputAttributes(['class' => 'font-mono text-xs', 'dir' => 'ltr', 'onclick' => 'this.select()'])
                        ->helperText(fn (): string => self::lastFetched(AdsConversionsLink::PURCHASES)),
                    TextInput::make('trials')
                        ->label('Paid trials')
                        ->readOnly()
                        ->copyable()
                        ->extraInputAttributes(['class' => 'font-mono text-xs', 'dir' => 'ltr', 'onclick' => 'this.select()'])
                        ->helperText(fn (): string => self::lastFetched(AdsConversionsLink::TRIALS)),
                    Placeholder::make('holds')
                        ->label('What the files hold')
                        ->content('No names or emails: only the click id, the conversion name, the time, the amount and the currency, for the last 90 days. The same sales are sent again each day: Google does not count a sale twice, and lists the ones it already has as duplicates in the results of the upload, which is expected. Each address holds this site\'s secret: keep it to the Google Ads account.'),
                ])
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Close')
                ->extraModalFooterActions([
                    Action::make('renewAdsConversionsLinks')
                        ->label('Make new links')
                        ->color('danger')
                        ->requiresConfirmation()
                        ->modalDescription('The two addresses now in Google Ads stop working until the new ones are put in its schedules.')
                        ->action(function (): void {
                            AdsConversionsLink::renewToken();
                            Notification::make()->title('New links were made. Open this again and put the new addresses in the Google Ads schedules.')->success()->send();
                        })
                        ->cancelParentActions(),
                ]),
            Action::make('googleCloudBill')
                ->label('Google Cloud bill')
                ->icon('heroicon-o-cloud')
                ->color('gray')
                ->modalHeading('Google Cloud bill')
                ->modalDescription('Google Cloud writes what it charges to a table of its own. With a key that may only read that table, the site can look at it. For now this is a look only: no bill is taken from it, and nothing in Spending or Profit changes. Each month\'s bill is still added by hand.')
                ->modalWidth('3xl')
                ->fillForm(fn (): array => ['table' => GoogleCloudBilling::table() ?? ''])
                ->schema([
                    Placeholder::make('kept')
                        ->label('Key kept here')
                        ->content(fn (): string => GoogleCloudBilling::account() !== null
                            ? 'For '.GoogleCloudBilling::account().'. It is kept encrypted and is never shown.'
                            : 'None yet.'),
                    FileUpload::make('key_file')
                        ->label(fn (): string => GoogleCloudBilling::account() !== null ? 'A new key file, to replace it' : 'Key file')
                        ->storeFiles(false)
                        ->maxSize(64)
                        ->required(fn (): bool => GoogleCloudBilling::account() === null)
                        ->helperText('The .json file Google Cloud downloads when a key is made for the account that reads the billing table (IAM and admin, Service accounts, the account, Keys, Add key). Give it to no one else.'),
                    TextInput::make('table')
                        ->label('The table\'s full name')
                        ->placeholder('project.dataset.table')
                        ->required()
                        ->maxLength(300)
                        ->extraInputAttributes(['dir' => 'ltr'])
                        ->helperText('As BigQuery shows it: the project, the dataset and the table, with dots between them.'),
                    Placeholder::make('last_look')
                        ->label('What the last look found')
                        ->content(fn (): HtmlString => new HtmlString(self::lastLook())),
                ])
                ->modalSubmitActionLabel('Save and look')
                ->action(function (array $data): void {
                    $file = $data['key_file'] ?? null;
                    $file = is_array($file) ? (array_values($file)[0] ?? null) : $file;
                    try {
                        GoogleCloudBilling::keep($file instanceof TemporaryUploadedFile ? (string) $file->get() : null, (string) $data['table']);
                    } catch (InvalidArgumentException $refused) {
                        Notification::make()->title('Not saved')->body($refused->getMessage())->danger()->persistent()->send();

                        return;
                    }
                    try {
                        $found = app(GoogleCloudBilling::class)->look();
                    } catch (RuntimeException $failed) {
                        Notification::make()->title('Saved, but the table could not be read')->body($failed->getMessage())->danger()->persistent()->send();

                        return;
                    }
                    Notification::make()
                        ->title('Saved. Google answered: '.number_format($found['rows']).' lines in the table')
                        ->body($found['last_filled'] ? 'Last filled by Google '.Carbon::parse($found['last_filled'])->format('j F Y, H:i').' UTC. Open this again to see each month.' : 'The table is still empty.')
                        ->success()
                        ->send();
                })
                ->extraModalFooterActions([
                    Action::make('forgetGoogleCloudKey')
                        ->label('Throw the key away')
                        ->color('danger')
                        ->visible(fn (): bool => GoogleCloudBilling::account() !== null)
                        ->requiresConfirmation()
                        ->modalDescription('The site stops being able to read the table. The key itself stays valid in Google Cloud until it is deleted there.')
                        ->action(function (): void {
                            GoogleCloudBilling::forget();
                            Notification::make()->title('The key was thrown away.')->success()->send();
                        })
                        ->cancelParentActions(),
                ]),
        ];
    }

    /** When Google Ads last fetched one of the two sales files. */
    private static function lastFetched(string $file): string
    {
        $at = AdsConversionsLink::lastFetched()[$file] ?? null;

        return $at === null
            ? 'Not fetched yet.'
            : 'Last fetched '.Carbon::parse($at)->diffForHumans().' ('.Carbon::parse($at)->utc()->format('j F Y, H:i').' UTC).';
    }

    /** The last look at Google Cloud's table, a line for each invoice month. */
    private static function lastLook(): string
    {
        $last = GoogleCloudBilling::lastCheck();
        if ($last === null) {
            return 'Nothing yet.';
        }
        $lines = [e(Carbon::parse($last['read_at'])->format('j F Y, H:i').' UTC: '.number_format((int) $last['rows']).' lines'
            .(($last['last_filled'] ?? null) ? ', last filled by Google '.Carbon::parse($last['last_filled'])->format('j F Y, H:i').' UTC' : '').'.')];
        foreach ($last['months'] ?? [] as $month => $its) {
            $name = preg_match('/^\d{4}-\d{2}$/', (string) $month) === 1 ? Carbon::createFromFormat('Y-m-d', $month.'-01')->format('F Y') : 'No invoice month';
            $lines[] = e($name.': used, after savings '.GoogleCloudBilling::amount((int) $its['use']).' · tax '.GoogleCloudBilling::amount((int) $its['tax'])
                .' · moved off the invoice '.GoogleCloudBilling::amount((int) $its['adjustments']).' · all lines '.GoogleCloudBilling::amount((int) $its['all']));
        }
        $lines[] = e('A new table is filled by Google over several days: a month is only right once its "used" figure is the one on Google\'s own billing page.');

        return implode('<br>', $lines);
    }
}

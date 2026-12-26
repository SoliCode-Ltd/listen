<?php

namespace App\Filament\Resources\ExpenseResource\Pages;

use App\Filament\Pages\Profit;
use App\Filament\Resources\ExpenseResource;
use App\Filament\Widgets\YourAds;
use App\Support\Billing\AdsAtAGlance;
use App\Support\Billing\AdsConversionsLink;
use App\Support\Billing\AdSpendFeed;
use App\Support\Billing\GoogleCloudBilling;
use App\Support\Billing\MetaAdSpend;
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

        // Facebook's, once a key was ever kept for it: when it last answered, or that it stopped.
        $facebook = MetaAdSpend::standing();

        return 'Everything the business pays for, so each month\'s profit can be worked out. '.$ads
            .($facebook === null ? '' : ' Facebook ads: '.lcfirst($facebook));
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
            Action::make('metaAdSpend')
                ->label('Automatic Facebook ads spend')
                ->icon('heroicon-o-arrow-path')
                ->color('gray')
                ->modalHeading('Automatic Facebook ads spend')
                ->modalDescription('The site can ask Facebook for the ad account\'s cost by itself, a day and a campaign at a time, with a key that may only read it. It asks every three hours and changes nothing in the ad account. The cost is what Facebook reports for running the ads on Facebook and Instagram; a tax or a fee added on its invoice is not in it.')
                ->modalWidth('3xl')
                // Only what is kept here is shown: Facebook is not asked until "Save and look" is pressed, and the key is never filled in.
                ->fillForm(fn (): array => ['account' => MetaAdSpend::account() ?? ''])
                ->schema([
                    Placeholder::make('kept')
                        ->label('Key kept here')
                        ->content(fn (): string => MetaAdSpend::key() !== null
                            ? 'One is kept'.(MetaAdSpend::account() !== null ? ' for ad account '.MetaAdSpend::account() : '').'. It is kept encrypted and is never shown.'
                            : 'None yet.'),
                    TextInput::make('key')
                        ->label(fn (): string => MetaAdSpend::key() !== null ? 'A new key, to replace it' : 'Key')
                        ->password()
                        ->autocomplete('off')
                        ->required(fn (): bool => MetaAdSpend::key() === null)
                        ->maxLength(1000)
                        ->extraInputAttributes(['dir' => 'ltr'])
                        ->helperText('The access token Facebook makes for a system user (Business settings, Users, System users, Generate token), with the permission ads_read only. Give that system user "View performance" on the ad account and nothing more. Paste it here yourself and send it to no one.'),
                    TextInput::make('account')
                        ->label('Ad account number')
                        ->placeholder('1234567890123456')
                        ->required()
                        ->maxLength(40)
                        ->extraInputAttributes(['dir' => 'ltr', 'inputmode' => 'numeric'])
                        ->helperText('The ad account\'s ID, as Ads Manager shows it: digits only.'),
                    Placeholder::make('typed')
                        ->label('Typed in by hand for the same days')
                        ->visible(fn (): bool => self::typedForFacebook() !== null)
                        ->content(fn (): HtmlString => new HtmlString((string) self::typedForFacebook())),
                    Placeholder::make('last_look')
                        ->label('What the last look found')
                        ->content(fn (): HtmlString => new HtmlString(self::lastFacebookLook())),
                ])
                ->modalSubmitActionLabel('Save and look')
                ->action(function (array $data): void {
                    try {
                        MetaAdSpend::keep((string) ($data['key'] ?? ''), (string) ($data['account'] ?? ''));
                    } catch (InvalidArgumentException $refused) {
                        Notification::make()->title('Not saved')->body($refused->getMessage())->danger()->persistent()->send();

                        return;
                    }
                    // The boxes above the list show the network's cost: worked out again, whatever Facebook said.
                    $this->dispatch(YourAds::CHANGED);
                    try {
                        $found = app(MetaAdSpend::class)->fetch(true);
                    } catch (RuntimeException $failed) {
                        Notification::make()->title('Saved, but Facebook could not be read')->body($failed->getMessage())->danger()->persistent()->send();

                        return;
                    }
                    Notification::make()
                        ->title('Saved. Facebook answered for '.($found['account']['name'] !== '' ? $found['account']['name'] : 'the ad account'))
                        ->body(($found['kept'] > 0
                            ? 'Its cost since '.Carbon::parse($found['from'])->format('j F Y').': '.AdsAtAGlance::amount($found['total_minor'] / 100, $found['currency']).', on '.$found['days'].' '.($found['days'] === 1 ? 'day' : 'days').'.'
                            : 'No cost since '.Carbon::parse($found['from'])->format('j F Y').'.')
                            .($found['typed_removed'] > 0 ? ' Removed, because Facebook\'s own figures now stand for those days: '.$found['typed_removed_as'].' typed in by hand.' : ''))
                        ->success()
                        ->persistent()
                        ->send();
                })
                ->extraModalFooterActions([
                    Action::make('forgetFacebookKey')
                        ->label('Throw the key away')
                        ->color('danger')
                        ->visible(fn (): bool => MetaAdSpend::key() !== null)
                        ->requiresConfirmation()
                        ->modalDescription('Facebook\'s cost stops arriving. What already arrived stays. The key itself stays valid at Facebook until it is revoked there.')
                        ->action(function (): void {
                            MetaAdSpend::forget();
                            $this->dispatch(YourAds::CHANGED);
                            Notification::make()->title('The key was thrown away.')->success()->send();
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

    /**
     * What was typed in by hand for Facebook and would give way to its own figures on "Save and
     * look", said before the button is pressed; null when there is nothing to say.
     */
    private static function typedForFacebook(): ?string
    {
        $typed = MetaAdSpend::typedOver();
        $lines = [];
        if ($typed['replaced']->isNotEmpty()) {
            $lines[] = e(MetaAdSpend::described($typed['replaced']).'. "Save and look" removes '.($typed['replaced']->count() === 1 ? 'it' : 'them')
                .' once Facebook has answered, so nothing is counted twice: its own figures take '.($typed['replaced']->count() === 1 ? 'its' : 'their').' place.');
        }
        if ($typed['left']->isNotEmpty()) {
            $lines[] = e('Left as it is, because it begins before the days Facebook is asked for: '.MetaAdSpend::described($typed['left']).'. Shorten it by hand if it reaches into them.');
        }

        return $lines === [] ? null : implode('<br>', $lines);
    }

    /** The last answer from Facebook's ad account, and what went wrong since if anything did. */
    private static function lastFacebookLook(): string
    {
        $state = MetaAdSpend::state();
        $last = MetaAdSpend::lastReceived();
        $failed = MetaAdSpend::failure();
        if ($last === null && $failed === null) {
            return 'Nothing yet.';
        }
        $lines = [];
        if ($last !== null) {
            $about = (array) ($state['account'] ?? []);
            $lines[] = e(Carbon::parse($last['at'])->utc()->format('j F Y, H:i').' UTC: '
                .(($about['name'] ?? '') !== '' ? $about['name'].', ' : '').'charged in '.$last['currency']
                .(($about['zone'] ?? '') !== '' ? ', days counted in '.$about['zone'].' time' : '').'.');
            $lines[] = e('From '.Carbon::parse($last['from'])->format('j F Y').' to '.Carbon::parse($last['to'])->format('j F Y').': '
                .($last['rows'] > 0 ? AdsAtAGlance::amount($last['total_minor'] / 100, $last['currency']).' in '.number_format((int) $last['rows']).' campaign '.((int) $last['rows'] === 1 ? 'day' : 'days') : 'no cost').'.'
                .(MetaAdSpend::coveredFrom() !== null ? ' Facebook\'s own figures stand from '.Carbon::parse(MetaAdSpend::coveredFrom())->format('j F Y').' on.' : ''));
        }
        if ($failed !== null) {
            $lines[] = e('Not read on '.Carbon::parse($failed['at'])->utc()->format('j F Y, H:i').' UTC: '.$failed['message']);
        }

        return implode('<br>', $lines);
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

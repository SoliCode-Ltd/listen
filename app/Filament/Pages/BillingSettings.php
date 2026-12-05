<?php

namespace App\Filament\Pages;

use App\Models\Plan;
use App\Models\SiteSetting;
use App\Services\Billing\ExtraCredits;
use App\Services\Billing\TrialEligibilityService;
use App\Services\LocalizedPricingService;
use App\Services\StripeProductSyncService;
use App\Support\OfferRollover;
use App\Support\YearlyOfferBanner;
use Carbon\Carbon;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Throwable;

class BillingSettings extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-credit-card';

    protected static string|\UnitEnum|null $navigationGroup = 'Billing';

    protected static ?int $navigationSort = 3;

    protected static ?string $title = 'Billing Settings';

    protected string $view = 'filament.pages.billing-settings';

    public ?array $data = [];

    public function mount(): void
    {
        $trialEligibility = app(TrialEligibilityService::class);
        $state = [
            'stripe_key_set' => ! empty(config('cashier.key', config('services.stripe.key'))),
            'stripe_secret_set' => ! empty(config('cashier.secret', config('services.stripe.secret'))),
            'stripe_webhook_secret_set' => ! empty(config('cashier.webhook.secret', config('services.stripe.webhook_secret'))),
            'yearly_discount_percentage' => (int) SiteSetting::get('billing_yearly_discount_percentage', '20'),
            'require_saved_payment_method' => (string) SiteSetting::get('billing_require_saved_payment_method', config('listen.billing.require_saved_payment_method', '1')) === '1',
            'grace_days' => (int) SiteSetting::get('billing_grace_days', config('listen.billing.grace_days', 7)),
            'webhook_emails_enabled' => (string) SiteSetting::get('billing_webhook_emails', config('listen.billing.webhook_email_enabled', '1')) === '1',
            'trial_enabled' => (string) SiteSetting::get('billing_trial_enabled', '1') === '1',
            'trial_plan_slugs' => $trialEligibility->allowedPlanSlugs()
                ?? Plan::query()->subscriptionPlans()->where('is_active', true)->where('price_cents', '>', 0)->pluck('slug')->all(),
            'trial_cycles' => $trialEligibility->allowedCycles(),
            'trial_quota_plan_slug' => (string) SiteSetting::get('billing_trial_quota_plan_slug', (string) config('listen.billing.creator_trial.quota_plan_slug', 'starter')),
            'trial_days' => (int) SiteSetting::get('billing_trial_days', (int) config('listen.billing.creator_trial.days', 7)),
            'pricing_forced_country_code' => (string) SiteSetting::get('pricing_forced_country_code', ''),
            'pricing_local_country_code' => (string) SiteSetting::get('pricing_local_country_code', 'EG'),
            'pricing_local_currency_code' => (string) SiteSetting::get('pricing_local_currency_code', 'EGP'),
            'pricing_local_detect_public_ip' => (string) SiteSetting::get('pricing_local_detect_public_ip', '0') === '1',
            'pricing_fallback_country_code' => (string) SiteSetting::get('pricing_fallback_country_code', 'US'),
            'pricing_fallback_currency_code' => (string) SiteSetting::get('pricing_fallback_currency_code', 'USD'),
            'manual_instapay_enabled' => (string) SiteSetting::get('manual_instapay_enabled', '0') === '1',
            'manual_instapay_payment_link' => (string) SiteSetting::get('manual_instapay_payment_link', ''),
            'manual_instapay_qr_image' => (string) SiteSetting::get('manual_instapay_qr_image', ''),
            'payment_logo_instapay' => (string) SiteSetting::get('payment_logo_instapay', ''),
            'manual_vodafone_cash_enabled' => (string) SiteSetting::get('manual_vodafone_cash_enabled', '0') === '1',
            'manual_vodafone_cash_payment_link' => (string) SiteSetting::get('manual_vodafone_cash_payment_link', ''),
            'manual_vodafone_cash_qr_image' => (string) SiteSetting::get('manual_vodafone_cash_qr_image', ''),
            'payment_logo_vodafone_cash' => (string) SiteSetting::get('payment_logo_vodafone_cash', ''),
            'payment_logo_stripe' => (string) SiteSetting::get('payment_logo_stripe', ''),
            'manual_payment_instructions_en' => (string) SiteSetting::get('manual_payment_instructions_en', ''),
            'manual_payment_instructions_ar' => (string) SiteSetting::get('manual_payment_instructions_ar', ''),
            'extra_credits_enabled' => filter_var(SiteSetting::get(ExtraCredits::ENABLED_SETTING, false), FILTER_VALIDATE_BOOL),
            'extra_credits_auto_open' => ExtraCredits::opensByItself(),
            'extra_credits_presets' => collect(ExtraCredits::presets())
                ->map(fn (int $cents, int $minutes): array => ['minutes' => $minutes, 'price_usd' => intdiv($cents, 100)])
                ->values()
                ->all(),
            'offer_auto_extend' => OfferRollover::enabled(),
            'offer_auto_extend_days' => OfferRollover::monthlyDays(),
            'offer_auto_extend_yearly_days' => OfferRollover::yearlyDays(),
            'offer_banner_enabled' => YearlyOfferBanner::enabled(),
            'offer_banner_ends_on' => (string) SiteSetting::get(YearlyOfferBanner::ENDS_ON, '') ?: null,
            'offer_banner_label_en' => (string) SiteSetting::get(YearlyOfferBanner::LABEL_EN, ''),
            'offer_banner_label_ar' => (string) SiteSetting::get(YearlyOfferBanner::LABEL_AR, ''),
            'offer_banner_button_en' => (string) SiteSetting::get(YearlyOfferBanner::BUTTON_EN, ''),
            'offer_banner_button_ar' => (string) SiteSetting::get(YearlyOfferBanner::BUTTON_AR, ''),
        ];

        $this->form->fill($state);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Stripe Connection')
                    ->description('Stripe API keys are set via environment variables (.env). This panel shows their current status.')
                    ->columns(3)
                    ->schema([
                        Placeholder::make('stripe_key_status')
                            ->label('Publishable Key')
                            ->content(fn (Get $get): string => $get('stripe_key_set')
                                ? '✅ Configured'
                                : '❌ Not set — add STRIPE_KEY to .env'),
                        Placeholder::make('stripe_secret_status')
                            ->label('Secret Key')
                            ->content(fn (Get $get): string => $get('stripe_secret_set')
                                ? '✅ Configured'
                                : '❌ Not set — add STRIPE_SECRET to .env'),
                        Placeholder::make('stripe_webhook_status')
                            ->label('Webhook Secret')
                            ->content(fn (Get $get): string => $get('stripe_webhook_secret_set')
                                ? '✅ Configured'
                                : '⚠️ Not set — add STRIPE_WEBHOOK_SECRET to .env'),
                    ]),

                Section::make('Stripe Products & Prices')
                    ->description('Stripe prices are now automatically synced from the Plans resource. Use the "Sync Stripe" button on each plan.')
                    ->schema([
                        Placeholder::make('stripe_sync_info')
                            ->label('How it works')
                            ->content('Go to Billing → Plans, then click "Sync Stripe" on any plan to create its product and prices in Stripe automatically. You no longer need to manually enter Price IDs.'),
                        Placeholder::make('stripe_plans_status')
                            ->label('Plans Status')
                            ->content(function (): string {
                                $plans = Plan::query()->subscriptionPlans()->where('is_active', true)->where('price_cents', '>', 0)->get();
                                $synced = $plans->filter(fn ($p) => $p->hasStripeConfig())->count();
                                $total = $plans->count();

                                return "{$synced} / {$total} plans synced to Stripe";
                            }),
                    ]),

                Section::make('Billing Behavior')
                    ->columns(3)
                    ->schema([
                        TextInput::make('yearly_discount_percentage')
                            ->label('Yearly Billing Discount (%)')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(99)
                            ->default(20)
                            ->suffix('%')
                            ->helperText('Discount applied when users choose yearly billing (e.g. 20 = 20% off). Affects pricing page, checkout, and Stripe prices. A plan\'s offer is for monthly billing only and never adds to this.')
                            ->live(onBlur: true)
                            ->afterStateUpdated(fn (Set $set, ?string $state) => $set('yearly_discount_preview', $state)),
                        Placeholder::make('yearly_discount_preview')
                            ->label('Yearly Multiplier Preview')
                            ->content(function (Get $get): string {
                                $percent = max(0, min(99, (int) ($get('yearly_discount_percentage') ?? 20)));
                                $multiplier = round(1 - ($percent / 100), 2);

                                return "Monthly price x 12 x {$multiplier} = yearly price ({$percent}% off)";
                            }),
                        Toggle::make('require_saved_payment_method')
                            ->label('Require Saved Payment Method')
                            ->helperText('Require users to have a payment method saved before subscribing.'),
                        TextInput::make('grace_days')
                            ->label('Grace Period (days)')
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(90)
                            ->default(7)
                            ->helperText('Days a member keeps their paid plan after a renewal payment fails. If it is still unpaid then, the subscription is canceled and they move to the free plan. The first payment after a free trial gets no grace days. Keep it shorter than Stripe\'s own retry period for failed payments, so Stripe keeps retrying the card throughout and never ends the subscription first, and shorter than a billing month, so no further renewal falls inside it.'),
                        Toggle::make('webhook_emails_enabled')
                            ->label('Webhook Email Notifications')
                            ->helperText('Send email notifications on subscription lifecycle events.'),
                    ]),

                Section::make('Offer dates')
                    ->description('Keeps the offers running until you end them. When the plans\' offer for as long as the member stays ("30% off every month") reaches its last day, that day moves on by itself, and so does the last day of the yearly offer bar below. Switch this off to let both end on their dates: while it is on, an earlier last day you set yourself moves on again. Once the plans\' offer has ended, members who bought under it keep it, but the yearly invite and the cancellation email no longer name a yearly saving for them, and the agents margin table counts the plans\' full prices.')
                    ->columns(2)
                    ->schema([
                        Toggle::make('offer_auto_extend')
                            ->label('Move the offers\' last day on by itself')
                            ->columnSpanFull(),
                        TextInput::make('offer_auto_extend_days')
                            ->label('Plans\' offer: days added each time')
                            ->numeric()->minValue(1)->maxValue(365)->required()
                            ->helperText('5: an offer until 10 December becomes until 15 December, then 20 December.'),
                        TextInput::make('offer_auto_extend_yearly_days')
                            ->label('Yearly offer bar: days added each time')
                            ->numeric()->minValue(1)->maxValue(365)->required()
                            ->helperText('10: a bar ending 15 December then ends 25 December.'),
                    ]),

                Section::make('Yearly offer banner')
                    ->description('A slim bar above the header of the public pages (home, pricing, voices, demo, agents, extension, contact, developers and the search pages) announcing the yearly discount set above. It is never shown on the sign-in and sign-up pages, inside the app, or to members who already pay yearly. Its button opens the pricing page on yearly, and while it is on the pricing page opens on yearly.')
                    ->columns(2)
                    ->schema([
                        Toggle::make('offer_banner_enabled')
                            ->label('Show the yearly offer bar')
                            ->helperText(fn (Get $get): string => 'Shows the yearly discount: now '.max(0, min(99, (int) ($get('yearly_discount_percentage') ?? 0))).'%, with ten either side faded. Hidden while the discount is 0.')
                            ->columnSpanFull(),
                        DatePicker::make('offer_banner_ends_on')
                            ->label('Last day of the offer')
                            ->native(false)
                            ->displayFormat('j F Y')
                            ->helperText('The bar says "Ends 31 December" and hides itself after this day. Leave empty for no end date (the bar then has no "Ends" part).'),
                        Placeholder::make('offer_banner_preview')
                            ->label('The bar reads')
                            ->content(function (Get $get): string {
                                $percent = max(0, min(99, (int) ($get('yearly_discount_percentage') ?? 0)));
                                $ends = filled($get('offer_banner_ends_on')) ? ' | Ends '.Carbon::parse($get('offer_banner_ends_on'))->format('j F') : '';
                                $label = trim((string) $get('offer_banner_label_en')) ?: (string) trans('ui.offer_banner.label', [], 'en');
                                $button = trim((string) $get('offer_banner_button_en')) ?: (string) trans('ui.offer_banner.button', [], 'en');

                                return "{$label} | {$percent}% off{$ends}   [{$button}]";
                            }),
                        TextInput::make('offer_banner_label_en')
                            ->label('Label (English)')
                            ->placeholder((string) trans('ui.offer_banner.label', [], 'en'))
                            ->maxLength(40)
                            ->live(onBlur: true)
                            ->helperText('Leave empty for the default. Hidden on phones, where the bar shows the discount, the last day and the button.'),
                        TextInput::make('offer_banner_label_ar')
                            ->label('Label (Arabic)')
                            ->placeholder((string) trans('ui.offer_banner.label', [], 'ar'))
                            ->maxLength(40)
                            ->extraInputAttributes(['dir' => 'rtl']),
                        TextInput::make('offer_banner_button_en')
                            ->label('Button (English)')
                            ->placeholder((string) trans('ui.offer_banner.button', [], 'en'))
                            ->maxLength(24)
                            ->live(onBlur: true),
                        TextInput::make('offer_banner_button_ar')
                            ->label('Button (Arabic)')
                            ->placeholder((string) trans('ui.offer_banner.button', [], 'ar'))
                            ->maxLength(24)
                            ->extraInputAttributes(['dir' => 'rtl']),
                    ]),

                Section::make('Extra credits')
                    ->description('Members on a paid plan whose credits run out buy more minutes once, from the studio. Card members pay by card; members who pay their plan by hand can also pay by InstaPay or Vodafone Cash (you approve those under Manual Payments). The plan\'s credits are used first. What is left moves on each time the plan renews and ends if the plan is cancelled or its renewal stays unpaid. Prices are whole US dollars: members see them in their own currency, rounded up, and cards are charged the dollars.')
                    ->schema([
                        Toggle::make('extra_credits_enabled')
                            ->label('Sell extra credits')
                            ->helperText(ExtraCredits::ready() ? 'Off: nobody is offered them, and the studio says the credits are used up, as before.' : 'Run the migrations first: the database has no place for extra credits yet.')
                            ->disabled(! ExtraCredits::ready()),
                        Toggle::make('extra_credits_auto_open')
                            ->label('Open the window by itself, once, when credits have run out')
                            ->helperText('On: the first time a member opens the studio after their credits ran out, the extra-credits window opens by itself, once. After "Not now" it does not come back by itself until they run out again; the "Add credits" button stays beside their balance. Off: it opens only when they press Generate or that button.'),
                        Repeater::make('extra_credits_presets')
                            ->label('Minutes on sale')
                            ->schema([
                                TextInput::make('minutes')
                                    ->label('Minutes')
                                    ->numeric()->integer()->minValue(1)->maxValue(10000)->required()
                                    ->live(onBlur: true)
                                    ->helperText(fn (Get $get): string => number_format(ExtraCredits::creditsFor((int) $get('minutes'))).' credits'),
                                TextInput::make('price_usd')
                                    ->label('Price (US dollars)')
                                    ->numeric()->integer()->minValue(1)->maxValue(1000)->required()->prefix('$')
                                    ->live(onBlur: true)
                                    ->helperText(function (Get $get): string {
                                        $cents = max(0, (int) $get('price_usd')) * 100;
                                        $pricing = app(LocalizedPricingService::class);

                                        return 'Egypt sees '.$pricing->formatAmount($pricing->convertUsdMinorToCurrency($cents, LocalizedPricingService::CURRENCY_EGP), LocalizedPricingService::CURRENCY_EGP, 'en');
                                    }),
                            ])
                            ->columns(2)
                            ->minItems(1)
                            ->maxItems(8)
                            ->reorderable(false)
                            ->addActionLabel('Add minutes')
                            ->helperText('Shown fewest minutes first. 30 minutes is chosen when the dialog opens, or the smallest when 30 is not on sale.'),
                    ]),

                Section::make('Card trial')
                    ->description('Customers can start the free trial on the plans and billing cycles checked below. Stripe charges that plan when the trial ends. Usage during the trial follows the cap below. Confirm and Pay is unchanged.')
                    ->columns(2)
                    ->schema([
                        Toggle::make('trial_enabled')
                            ->label('Enable free card trial')
                            ->helperText('Off removes the trial button, the pricing callout, and the homepage callout. People already in a trial keep it until it ends or they cancel. Confirm and Pay stays available.')
                            ->dehydrated()
                            ->columnSpanFull(),
                        CheckboxList::make('trial_plan_slugs')
                            ->label('Plans that offer the trial')
                            ->options(fn (): array => Plan::query()->subscriptionPlans()
                                ->where('is_active', true)
                                ->where('price_cents', '>', 0)
                                ->orderBy('price_cents')
                                ->get()
                                ->mapWithKeys(fn (Plan $plan): array => [
                                    (string) $plan->slug => $plan->hasStripeConfig()
                                        ? (string) $plan->name
                                        : $plan->name.' (no Stripe price yet)',
                                ])
                                ->all())
                            ->columns(2)
                            ->bulkToggleable()
                            ->helperText('Unchecked plans keep normal checkout only. The trial button, the pricing chip, and the pricing line follow this list. Nothing checked hides the trial everywhere. People already in a trial keep it.'),
                        CheckboxList::make('trial_cycles')
                            ->label('Billing cycles that offer the trial')
                            ->options([
                                'monthly' => 'Monthly',
                                'yearly' => 'Yearly',
                            ])
                            ->columns(2)
                            ->helperText('A yearly trial charges the full yearly price when it ends. A plan also needs a Stripe price for that cycle.'),
                        Select::make('trial_quota_plan_slug')
                            ->label('Usage cap during the trial')
                            ->options(fn (): array => Plan::query()->subscriptionPlans()
                                ->where('is_active', true)
                                ->orderBy('price_cents')
                                ->pluck('name', 'slug')
                                ->all())
                            ->required()
                            ->native(false)
                            ->helperText('The customer keeps the features of the plan they picked. Character and minute limits follow this plan, with overage off. Starter is the default cap.'),
                        TextInput::make('trial_days')
                            ->label('Trial length (days)')
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(90)
                            ->required()
                            ->default(7)
                            ->helperText('New trials use this length. A trial that already started keeps its original end date.'),
                    ]),

                Section::make('Country Detection & Fallback')
                    ->columns(3)
                    ->schema([
                        TextInput::make('pricing_forced_country_code')
                            ->label('Force Country Code')
                            ->maxLength(2)
                            ->placeholder('EG')
                            ->helperText('Optional global override for testing or temporary launches.'),
                        TextInput::make('pricing_local_country_code')
                            ->label('Local Dev Country Code')
                            ->maxLength(2)
                            ->required()
                            ->default('EG')
                            ->helperText('Used on localhost, .test, .local, and private-network development requests.'),
                        TextInput::make('pricing_local_currency_code')
                            ->label('Local Dev Currency')
                            ->maxLength(3)
                            ->required()
                            ->default('EGP')
                            ->helperText('Keeps local development pricing aligned with the local market override.'),
                        Toggle::make('pricing_local_detect_public_ip')
                            ->label('Use Public IP Lookup on Localhost')
                            ->helperText('Optional. When enabled, localhost tries public-IP geolocation before using the local dev market.'),
                        TextInput::make('pricing_fallback_country_code')
                            ->label('Fallback Country Code')
                            ->maxLength(2)
                            ->required()
                            ->default('US'),
                        TextInput::make('pricing_fallback_currency_code')
                            ->label('Fallback Currency')
                            ->maxLength(3)
                            ->required()
                            ->default('USD'),
                        Placeholder::make('pricing_detection_order')
                            ->label('Detection Order')
                            ->columnSpanFull()
                            ->content('For localhost/private-network requests, local market override is applied first (or public-IP lookup if enabled). For public traffic, trusted CDN headers are checked first, then IP geolocation providers and Accept-Language region. If no signal is available, fallback market is used.'),
                    ]),

                Section::make('Egypt Manual Payment Methods')
                    ->description('Shown directly on the billing page for Egyptian visitors.')
                    ->schema([
                        Tabs::make('manual_payment_tabs')
                            ->columnSpanFull()
                            ->tabs([
                                Tab::make('Stripe')
                                    ->schema([
                                        FileUpload::make('payment_logo_stripe')
                                            ->label('Stripe Logo')
                                            ->disk('public')
                                            ->directory('settings/payments/logos')
                                            ->image()
                                            ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp'])
                                            ->imageEditor()
                                            ->maxSize(2048)
                                            ->helperText('Recommended: transparent PNG/WebP, wide ratio for best checkout card rendering.'),
                                    ]),
                                Tab::make('InstaPay')
                                    ->columns(2)
                                    ->schema([
                                        Toggle::make('manual_instapay_enabled')
                                            ->label('Enable InstaPay')
                                            ->columnSpanFull(),
                                        FileUpload::make('payment_logo_instapay')
                                            ->label('InstaPay Logo')
                                            ->disk('public')
                                            ->directory('settings/payments/logos')
                                            ->image()
                                            ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp'])
                                            ->imageEditor()
                                            ->maxSize(2048)
                                            ->helperText('Use the official brand logo image (PNG/WebP preferred).'),
                                        TextInput::make('manual_instapay_payment_link')
                                            ->label('InstaPay Payment Link')
                                            ->url()
                                            ->maxLength(500)
                                            ->helperText('Optional. Users can open this link directly to continue payment.'),
                                        FileUpload::make('manual_instapay_qr_image')
                                            ->label('InstaPay QR Image')
                                            ->disk('public')
                                            ->directory('settings/payments/qr')
                                            ->image()
                                            ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp'])
                                            ->imageEditor()
                                            ->maxSize(4096)
                                            ->helperText('Optional. Upload PNG/JPG/WebP QR code image.')
                                            ->columnSpanFull(),
                                    ]),
                                Tab::make('Vodafone Cash')
                                    ->columns(2)
                                    ->schema([
                                        Toggle::make('manual_vodafone_cash_enabled')
                                            ->label('Enable Vodafone Cash')
                                            ->columnSpanFull(),
                                        FileUpload::make('payment_logo_vodafone_cash')
                                            ->label('Vodafone Cash Logo')
                                            ->disk('public')
                                            ->directory('settings/payments/logos')
                                            ->image()
                                            ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp'])
                                            ->imageEditor()
                                            ->maxSize(2048)
                                            ->helperText('Use the official brand logo image (PNG/WebP preferred).'),
                                        TextInput::make('manual_vodafone_cash_payment_link')
                                            ->label('Vodafone Cash Payment Link')
                                            ->url()
                                            ->maxLength(500)
                                            ->helperText('Optional. Users can open this link directly to continue payment.'),
                                        FileUpload::make('manual_vodafone_cash_qr_image')
                                            ->label('Vodafone Cash QR Image')
                                            ->disk('public')
                                            ->directory('settings/payments/qr')
                                            ->image()
                                            ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp'])
                                            ->imageEditor()
                                            ->maxSize(4096)
                                            ->helperText('Optional. Upload PNG/JPG/WebP QR code image.')
                                            ->columnSpanFull(),
                                    ]),
                                Tab::make('Instructions')
                                    ->schema([
                                        Textarea::make('manual_payment_instructions_en')
                                            ->label('Manual Instructions (English)')
                                            ->rows(3),
                                        Textarea::make('manual_payment_instructions_ar')
                                            ->label('Manual Instructions (Arabic)')
                                            ->rows(3),
                                    ]),
                            ]),
                    ]),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $data = $this->form->getState();
        $group = 'billing';
        $yearlyDiscountBefore = SiteSetting::yearlyDiscountPercent();
        // Save yearly discount
        if (array_key_exists('yearly_discount_percentage', $data)) {
            SiteSetting::set('billing_yearly_discount_percentage', (string) max(0, min(99, (int) $data['yearly_discount_percentage'])), $group);
        }
        // Offers that move on by themselves
        if (array_key_exists('offer_auto_extend', $data)) {
            SiteSetting::set(OfferRollover::ENABLED, $data['offer_auto_extend'] ? '1' : '0', OfferRollover::GROUP);
        }
        foreach ([OfferRollover::MONTHLY_DAYS, OfferRollover::YEARLY_DAYS] as $key) {
            if (array_key_exists($key, $data)) {
                SiteSetting::set($key, (string) max(1, min(365, (int) $data[$key])), OfferRollover::GROUP);
            }
        }
        // The yearly offer bar
        if (array_key_exists('offer_banner_enabled', $data)) {
            SiteSetting::set(YearlyOfferBanner::ENABLED, $data['offer_banner_enabled'] ? '1' : '0', YearlyOfferBanner::GROUP);
        }
        if (array_key_exists('offer_banner_ends_on', $data)) {
            $endsOn = filled($data['offer_banner_ends_on']) ? Carbon::parse($data['offer_banner_ends_on'])->toDateString() : '';
            SiteSetting::set(YearlyOfferBanner::ENDS_ON, $endsOn, YearlyOfferBanner::GROUP);
        }
        foreach ([YearlyOfferBanner::LABEL_EN, YearlyOfferBanner::LABEL_AR, YearlyOfferBanner::BUTTON_EN, YearlyOfferBanner::BUTTON_AR] as $key) {
            if (array_key_exists($key, $data)) {
                SiteSetting::set($key, trim((string) $data[$key]), YearlyOfferBanner::GROUP);
            }
        }
        // Extra credits
        if (array_key_exists('extra_credits_auto_open', $data)) {
            SiteSetting::set(ExtraCredits::AUTO_OPEN_SETTING, $data['extra_credits_auto_open'] ? '1' : '0', $group);
        }
        if (array_key_exists('extra_credits_enabled', $data)) {
            SiteSetting::set(ExtraCredits::ENABLED_SETTING, $data['extra_credits_enabled'] ? '1' : '0', $group);
        }
        if (array_key_exists('extra_credits_presets', $data)) {
            $presets = [];
            foreach ((array) $data['extra_credits_presets'] as $row) {
                $minutes = (int) ($row['minutes'] ?? 0);
                $dollars = (int) ($row['price_usd'] ?? 0);
                if ($minutes >= 1 && $dollars >= 1) {
                    $presets[$minutes] = $dollars * 100;
                }
            }
            ksort($presets);
            if ($presets !== []) {
                SiteSetting::set(ExtraCredits::PRESETS_SETTING, json_encode($presets), $group);
            }
        }
        // Save billing behavior settings
        if (array_key_exists('require_saved_payment_method', $data)) {
            SiteSetting::set('billing_require_saved_payment_method', $data['require_saved_payment_method'] ? '1' : '0', $group);
        }
        if (array_key_exists('grace_days', $data)) {
            SiteSetting::set('billing_grace_days', (string) (int) $data['grace_days'], $group);
        }
        if (array_key_exists('webhook_emails_enabled', $data)) {
            SiteSetting::set('billing_webhook_emails', $data['webhook_emails_enabled'] ? '1' : '0', $group);
        }
        SiteSetting::set(
            'billing_trial_enabled',
            filter_var($data['trial_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN) ? '1' : '0',
            $group
        );
        if (array_key_exists('trial_plan_slug', $data)) {
            SiteSetting::set('billing_trial_plan_slug', strtolower(trim((string) $data['trial_plan_slug'])), $group);
        }
        if (array_key_exists('trial_plan_slugs', $data)) {
            $slugs = array_values(array_unique(array_map(
                fn ($slug): string => strtolower(trim((string) $slug)),
                (array) ($data['trial_plan_slugs'] ?? [])
            )));
            SiteSetting::set('billing_trial_plan_slugs', json_encode($slugs), $group);
        }
        if (array_key_exists('trial_cycles', $data)) {
            $cycles = array_values(array_intersect(TrialEligibilityService::CYCLES, (array) ($data['trial_cycles'] ?? [])));
            SiteSetting::set('billing_trial_cycles', json_encode($cycles), $group);
        }
        if (array_key_exists('trial_quota_plan_slug', $data)) {
            SiteSetting::set('billing_trial_quota_plan_slug', strtolower(trim((string) $data['trial_quota_plan_slug'])), $group);
        }
        if (array_key_exists('trial_days', $data)) {
            SiteSetting::set('billing_trial_days', (string) max(1, min(90, (int) $data['trial_days'])), $group);
        }
        if (array_key_exists('pricing_forced_country_code', $data)) {
            SiteSetting::set('pricing_forced_country_code', strtoupper(trim((string) $data['pricing_forced_country_code'])), $group);
        }
        if (array_key_exists('pricing_local_country_code', $data)) {
            SiteSetting::set('pricing_local_country_code', strtoupper(trim((string) $data['pricing_local_country_code'])), $group);
        }
        if (array_key_exists('pricing_local_currency_code', $data)) {
            SiteSetting::set('pricing_local_currency_code', strtoupper(trim((string) $data['pricing_local_currency_code'])), $group);
        }
        if (array_key_exists('pricing_local_detect_public_ip', $data)) {
            SiteSetting::set('pricing_local_detect_public_ip', $data['pricing_local_detect_public_ip'] ? '1' : '0', $group);
        }
        if (array_key_exists('pricing_fallback_country_code', $data)) {
            SiteSetting::set('pricing_fallback_country_code', strtoupper(trim((string) $data['pricing_fallback_country_code'])), $group);
        }
        if (array_key_exists('pricing_fallback_currency_code', $data)) {
            SiteSetting::set('pricing_fallback_currency_code', strtoupper(trim((string) $data['pricing_fallback_currency_code'])), $group);
        }
        if (array_key_exists('manual_instapay_enabled', $data)) {
            SiteSetting::set('manual_instapay_enabled', $data['manual_instapay_enabled'] ? '1' : '0', $group);
        }
        if (array_key_exists('manual_instapay_payment_link', $data)) {
            SiteSetting::set('manual_instapay_payment_link', trim((string) $data['manual_instapay_payment_link']), $group);
        }
        if (array_key_exists('manual_instapay_qr_image', $data)) {
            SiteSetting::set('manual_instapay_qr_image', trim((string) $data['manual_instapay_qr_image']), $group);
        }
        if (array_key_exists('payment_logo_instapay', $data)) {
            SiteSetting::set('payment_logo_instapay', trim((string) $data['payment_logo_instapay']), $group);
        }
        if (array_key_exists('manual_vodafone_cash_enabled', $data)) {
            SiteSetting::set('manual_vodafone_cash_enabled', $data['manual_vodafone_cash_enabled'] ? '1' : '0', $group);
        }
        if (array_key_exists('manual_vodafone_cash_payment_link', $data)) {
            SiteSetting::set('manual_vodafone_cash_payment_link', trim((string) $data['manual_vodafone_cash_payment_link']), $group);
        }
        if (array_key_exists('manual_vodafone_cash_qr_image', $data)) {
            SiteSetting::set('manual_vodafone_cash_qr_image', trim((string) $data['manual_vodafone_cash_qr_image']), $group);
        }
        if (array_key_exists('payment_logo_vodafone_cash', $data)) {
            SiteSetting::set('payment_logo_vodafone_cash', trim((string) $data['payment_logo_vodafone_cash']), $group);
        }
        if (array_key_exists('payment_logo_stripe', $data)) {
            SiteSetting::set('payment_logo_stripe', trim((string) $data['payment_logo_stripe']), $group);
        }
        if (array_key_exists('manual_payment_instructions_en', $data)) {
            SiteSetting::set('manual_payment_instructions_en', trim((string) $data['manual_payment_instructions_en']), $group);
        }
        if (array_key_exists('manual_payment_instructions_ar', $data)) {
            SiteSetting::set('manual_payment_instructions_ar', trim((string) $data['manual_payment_instructions_ar']), $group);
        }

        SiteSetting::flushGroupCache($group);

        Notification::make()
            ->title('Billing settings saved')
            ->success()
            ->send();

        // The site shows the new yearly price at once; Stripe charges it only once
        // each plan has a yearly price at the new discount.
        if (SiteSetting::yearlyDiscountPercent() !== $yearlyDiscountBefore) {
            $this->syncYearlyPrices();
        }
    }

    /**
     * Gives every plan its Stripe yearly price at the new discount (the live
     * site only: StripeProductSyncService leaves Stripe alone elsewhere), and
     * says which plans did not get it.
     */
    private function syncYearlyPrices(): void
    {
        $sync = app(StripeProductSyncService::class);
        if (! $sync->isConfigured()) {
            return;
        }

        try {
            $result = $sync->syncAllPlans();
        } catch (Throwable $e) {
            $result = ['synced' => 0, 'failed' => 1, 'skipped' => 0, 'errors' => ['all plans' => $e->getMessage()]];
        }

        if ($result['failed'] > 0) {
            Notification::make()
                ->title('Yearly prices: the Stripe sync failed')
                ->body(collect($result['errors'])->map(fn ($error, $slug): string => $slug.': '.$error)->implode("\n")
                    ."\nYearly checkouts on these plans may still charge the old price. Use \"Sync Stripe\" on each plan to try again.")
                ->danger()
                ->persistent()
                ->send();

            return;
        }

        if ($result['skipped'] > 0) {
            Notification::make()
                ->title('Yearly prices not changed in Stripe')
                ->body(StripeProductSyncService::SKIPPED_MESSAGE)
                ->warning()
                ->send();

            return;
        }

        Notification::make()
            ->title('Yearly prices synced to Stripe')
            ->body('Plans synced: '.$result['synced'].'. New yearly checkouts are charged at the new discount.')
            ->success()
            ->send();
    }
}

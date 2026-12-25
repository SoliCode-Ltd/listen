{{--
    The help@ mailbox (part 1) and Amazon's sending service (part 2): App\Filament\Pages\NewsletterMailbox.
    Figures first, then the fields, then the long explanations, folded away.
--}}
@php
    use App\Filament\Pages\NeverEmailList;
    use App\Services\Newsletter\AmazonShare;
    use App\Support\Mail\EmailsSent;
    use App\Support\Mail\SendingService;
    use Illuminate\Support\HtmlString;

    $sent = $this->emailsSent();
    $newsletters = $this->newsletterFigures();
    $notices = $this->noticeFigures();
    $box = 'min-w-0 rounded-xl bg-white p-3.5 sm:p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10';
    $title = 'text-base font-semibold text-gray-950 dark:text-white';
    $period = 'text-sm text-gray-500 dark:text-gray-400';
    // Who sent them. The names stand beside the colours, so neither is needed to read the other.
    $colours = [AmazonShare::AMAZON => 'bg-blue-600 dark:bg-blue-500', AmazonShare::MAILBOX => 'bg-gray-400 dark:bg-gray-500'];
@endphp
<x-filament-panels::page>
    <div class="flex flex-col gap-6" data-mailbox-overview>
        @foreach ($this->alerts() as $alert)
            <div @class([
                'flex items-start gap-3 rounded-xl p-4 text-sm ring-1',
                'bg-danger-50 text-danger-700 ring-danger-600/20 dark:bg-danger-400/10 dark:text-danger-400 dark:ring-danger-400/30' => $alert['tone'] === 'danger',
                'bg-warning-50 text-warning-700 ring-warning-600/20 dark:bg-warning-400/10 dark:text-warning-400 dark:ring-warning-400/30' => $alert['tone'] === 'warning',
            ]) role="status" data-mailbox-alert="{{ $alert['tone'] }}">
                <x-filament::icon icon="heroicon-o-exclamation-triangle" class="h-5 w-5 shrink-0" />
                <p class="min-w-0">{{ $alert['text'] }}</p>
            </div>
        @endforeach

        {{-- A list with the states at its end on a phone, one line on a wider screen. --}}
        <dl class="divide-y divide-gray-100 rounded-xl bg-white px-4 shadow-sm ring-1 ring-gray-950/5 sm:flex sm:flex-wrap sm:gap-x-8 sm:divide-y-0 sm:py-1 dark:divide-white/5 dark:bg-gray-900 dark:ring-white/10">
            @foreach ($this->services() as $name => [$state, $tone])
                <div class="flex items-center justify-between gap-2 py-2.5" data-mailbox-service="{{ $name }}">
                    <dt class="{{ $period }}">{{ $name }}</dt>
                    <dd class="shrink-0"><x-filament::badge :color="$tone">{{ $state }}</x-filament::badge></dd>
                </div>
            @endforeach
        </dl>

        <section>
            <h2 class="{{ $title }}">Emails sent</h2>
            <p class="{{ $period }}">Last 7 days</p>

            <div class="mt-3 grid grid-cols-2 gap-3 sm:gap-4 {{ isset($sent['boxes'][EmailsSent::OTHER]) ? 'xl:grid-cols-5' : 'lg:grid-cols-4' }}" data-emails-sent>
                @foreach ($sent['boxes'] as $kind => $line)
                    @if ($kind === 'all')
                        <div class="{{ $box }} col-span-full sm:p-6" data-sent="all">
                            <h3 class="flex items-center gap-2 text-sm font-medium text-gray-950 dark:text-white">
                                <x-filament::icon :icon="$line['icon']" class="h-5 w-5 shrink-0 text-gray-400 dark:text-gray-500" />
                                {{ $line['label'] }}
                            </h3>
                            <div class="mt-3 flex flex-wrap items-end gap-x-10 gap-y-3">
                                <p>
                                    <span class="block text-5xl font-semibold tracking-tight text-gray-950 dark:text-white" data-week>{{ $line['week'] }}</span>
                                    <span class="mt-1 block {{ $period }}">in the last 7 days</span>
                                </p>
                                <p>
                                    <span class="block text-2xl font-semibold tracking-tight text-gray-950 dark:text-white" data-day>{{ $line['day'] }}</span>
                                    <span class="mt-1 block {{ $period }}">in the last 24 hours</span>
                                </p>
                            </div>
                            @if ($line['by'] !== [])
                                <div class="mt-5 flex h-2.5 gap-0.5" aria-hidden="true">
                                    @foreach ($line['by'] as $by)
                                        <div class="min-w-2 rounded-full {{ $colours[$by['service']] }}" style="flex: {{ $by['share'] }} 1 0"></div>
                                    @endforeach
                                </div>
                                <ul class="mt-3 flex flex-wrap gap-x-6 gap-y-1 text-sm text-gray-600 dark:text-gray-300">
                                    @foreach ($line['by'] as $by)
                                        <li class="flex items-center gap-2" data-by="{{ $by['service'] }}">
                                            <span class="h-2.5 w-2.5 shrink-0 rounded-full {{ $colours[$by['service']] }}" aria-hidden="true"></span>
                                            {{ $by['name'] }} <strong class="font-semibold text-gray-950 dark:text-white">{{ $by['emails'] }}</strong>
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                        </div>
                    @else
                        <div class="{{ $box }} row-span-4 grid grid-cols-1 grid-rows-subgrid gap-y-0 {{ $loop->last && $loop->iteration % 2 === 0 ? 'max-xl:col-span-full' : '' }}" data-sent="{{ $kind }}">
                            <h3 class="flex items-start gap-2 text-sm text-gray-600 dark:text-gray-300">
                                <x-filament::icon :icon="$line['icon']" class="h-5 w-5 shrink-0 text-gray-400 dark:text-gray-500" />
                                <span class="min-w-0">{{ $line['label'] }}</span>
                            </h3>
                            <p class="mt-3 text-3xl font-semibold tracking-tight text-gray-950 dark:text-white" data-week>{{ $line['week'] }}</p>
                            <ul class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                @foreach ($line['by'] as $by)
                                    <li class="flex items-center gap-1.5 leading-5" data-by="{{ $by['service'] }}">
                                        <span class="h-2 w-2 shrink-0 rounded-full {{ $colours[$by['service']] }}" aria-hidden="true"></span>
                                        {{ $by['name'] }} {{ $by['emails'] }}
                                    </li>
                                @endforeach
                            </ul>
                            <p class="mt-3 flex items-baseline justify-between gap-2 border-t border-gray-100 pt-3 text-xs text-gray-500 dark:border-white/10 dark:text-gray-400">
                                Last 24 hours
                                <span class="text-sm font-semibold text-gray-950 dark:text-white" data-day>{{ $line['day'] }}</span>
                            </p>
                        </div>
                    @endif
                @endforeach
            </div>

            @if ($sent['note'] !== null)
                <p class="mt-3 text-xs text-gray-500 dark:text-gray-400" data-sent-note>{{ $sent['note'] }}</p>
            @endif
        </section>

        {{-- Side by side on a wide screen, where both share the same rows (heading, the three of a box, the line under them), so their boxes end together. --}}
        <div class="grid gap-6 xl:grid-cols-3 xl:gap-y-0">
            <section class="min-w-0 xl:row-span-5 xl:grid xl:grid-cols-1 xl:grid-rows-subgrid">
                <div>
                    <h2 class="{{ $title }}">Newsletters through Amazon</h2>
                    <p class="{{ $period }}">Last 24 hours</p>
                </div>

                @if (is_string($newsletters))
                    <p class="{{ $box }} mt-3 text-sm text-gray-700 xl:row-span-3 dark:text-gray-200" data-newsletter-state>{{ $newsletters }}</p>
                @else
                    <dl class="mt-3 grid grid-cols-2 gap-3 sm:gap-4 xl:row-span-3 xl:grid-rows-subgrid xl:gap-y-0">
                        @include('filament.pages.partials.figure-box', [
                            'figure' => 'newsletters-sent', 'icon' => 'heroicon-o-paper-airplane', 'label' => 'Sent',
                            'number' => number_format($newsletters['sent']), 'detail' => 'of '.number_format($newsletters['limit']).' allowed',
                            'share' => $newsletters['limit'] > 0 ? min(100, 100 * $newsletters['sent'] / $newsletters['limit']) : null,
                        ])
                        @include('filament.pages.partials.figure-box', [
                            'figure' => 'newsletters-waiting', 'icon' => 'heroicon-o-queue-list', 'label' => 'Waiting',
                            'number' => number_format($newsletters['waiting']), 'detail' => 'to go out',
                        ])
                    </dl>
                @endif
            </section>

            <section class="min-w-0 xl:col-span-2 xl:row-span-5 xl:grid xl:grid-cols-1 xl:grid-rows-subgrid">
                <div>
                    <h2 class="{{ $title }}">Returned-email notices</h2>
                    <p class="{{ $period }}">All email through Amazon, last 7 days</p>
                </div>

                @if (is_string($notices))
                    <p class="{{ $box }} mt-3 text-sm text-gray-700 xl:row-span-3 dark:text-gray-200" data-notices-state>{{ $notices }}</p>
                @else
                    <dl class="mt-3 grid grid-cols-2 gap-3 sm:gap-4 lg:grid-cols-4 xl:row-span-3 xl:grid-rows-subgrid xl:gap-y-0">
                        @include('filament.pages.partials.figure-box', [
                            'figure' => 'returned', 'icon' => 'heroicon-o-x-circle', 'label' => 'Came back for good',
                            'number' => number_format($notices['permanent']), 'detail' => 'Address not working',
                        ])
                        @include('filament.pages.partials.figure-box', [
                            'figure' => 'spam', 'icon' => 'heroicon-o-flag', 'label' => 'Spam reports',
                            'number' => number_format($notices['complaints']), 'detail' => 'Reader pressed "spam"',
                            'alarm' => $notices['complaints'] > 0,
                        ])
                        @include('filament.pages.partials.figure-box', [
                            'figure' => 'returned-for-now', 'icon' => 'heroicon-o-arrow-uturn-left', 'label' => 'Came back for now',
                            'number' => number_format($notices['temporary']), 'detail' => 'Full inbox or auto-reply',
                        ])
                        @include('filament.pages.partials.figure-box', [
                            'figure' => 'held', 'icon' => 'heroicon-o-no-symbol', 'label' => 'Addresses held',
                            'number' => number_format($notices['held']),
                            'detail' => new HtmlString('In all. <a href="'.e(NeverEmailList::getUrl()).'" class="font-medium text-primary-600 hover:underline dark:text-primary-400">See the list</a>'),
                        ])
                    </dl>
                    <p class="mt-3 text-xs text-gray-500 dark:text-gray-400" data-notices-last>
                        The site is reading Amazon's notices.
                        @if ($notices['last'] !== null)
                            Last notice: {{ $notices['last'] }}.
                        @endif
                        @if ($notices['other'] > 0)
                            {{ number_format($notices['other']) }} other {{ $notices['other'] === 1 ? 'notice' : 'notices' }} in these 7 days.
                        @endif
                    </p>
                @endif
            </section>
        </div>
    </div>

    <form wire:submit="save" data-mailbox-and-sending>
        {{ $this->form }}

        <div class="mt-6">
            <x-filament::button type="submit" icon="heroicon-o-check">
                Save
            </x-filament::button>
        </div>
    </form>

    <x-filament::section collapsible collapsed data-mailbox-how>
        <x-slot name="heading">How it works</x-slot>
        <x-slot name="description">What each email, limit and notice means, and how to set it up.</x-slot>

        <div class="grid gap-x-10 gap-y-6 text-sm text-gray-600 lg:grid-cols-2 dark:text-gray-300 [&_h3]:mb-1 [&_h3]:font-semibold [&_h3]:text-gray-950 dark:[&_h3]:text-white">
            <div>
                <h3>The mailbox</h3>
                <p>Members' replies arrive in it, and you read and answer there. Its provider closes sending for the day after ten emails come back; email sent through Amazon comes back to Amazon instead.</p>
                <p class="mt-2">To set it up, sign in at https://app.titan.email/mail/ as that mailbox, open Settings, and turn on Enable Titan on other apps. Two-factor authentication on the mailbox blocks sending even when the password is correct. Titan only lets the mailbox's own address appear in the From line.</p>
            </div>
            <div>
                <h3>Amazon</h3>
                <p>With nothing ticked, every email is sent by the mailbox in part 1, as always. Members see the same sender either way, and their replies still arrive in the mailbox.</p>
                <p class="mt-2">Send a test through Amazon before you tick anything. If Amazon answers that an address is not verified, its account is still in test mode, where it only sends to addresses confirmed in Amazon: tick nothing until Amazon has allowed sending to everyone.</p>
            </div>
            <div>
                <h3>Emails sent</h3>
                <p>An email is counted once Amazon or the mailbox has taken it, whether or not it comes back later. Test messages from this page and newsletter examples are not counted; a test copy of an account email is. The checkout reminder goes to someone who opened the checkout and left.</p>
            </div>
            <div>
                <h3>Sign-in emails</h3>
                <p>The link that confirms an address, and the link to choose a new password. If Amazon does not take one, that email is sent by the mailbox instead, so a member can always get in.</p>
            </div>
            <div>
                <h3>Account emails</h3>
                <p>Welcome after paying, plan change, cancellation, reminders before a plan ends, credits ended, a declined payment or renewal, billing notices, and the apology after a voice failed. The reminder to someone who opened the checkout and left is always sent by the mailbox: it is not an email they asked for.</p>
            </div>
            @if (SendingService::offers(SendingService::NEWSLETTER))
                <div>
                    <h3>Newsletters</h3>
                    <p>Only to addresses a person has proved or pays with: the email was confirmed by its link, the account signs in with Google or Apple, or the member has paid. Those are not held to the mailbox's daily limit: they have the two limits in part 2, and a stop rule. Every other address (an older account that was never asked to confirm, an address typed by hand) still gets its newsletter from the mailbox, slowly, inside the mailbox's own limits (a minute, an hour, a day). An example leaves the way its address would.</p>
                </div>
            @endif
            <div>
                <h3>The two limits</h3>
                <p>The 24 hours are the last 24 hours, not a calendar day, as Amazon counts. Both must stay under the numbers on Amazon's account dashboard (daily sending quota, maximum send rate), because sign-in and account emails share them. The site cannot read Amazon's numbers, so it goes by these. The speed is a ceiling: the real speed is what Amazon takes over one connection.</p>
            </div>
            <div data-stop-rule>
                <h3>The stop rule</h3>
                <p>The site stops sending newsletters through Amazon until you release it, here or on the newsletter, when of the newsletter emails sent in the last 24 hours, or in the last 7 days:</p>
                <ul class="mt-2 list-disc ps-5">
                    <li>{{ AmazonShare::MIN_BOUNCES }} or more came back for good, and that is {{ AmazonShare::BOUNCE_RATE * 100 }}% of them or more, or</li>
                    <li>{{ AmazonShare::MIN_COMPLAINTS }} or more were reported as spam, and that is {{ AmazonShare::COMPLAINT_RATE * 100 }}% of them or more (1 in {{ number_format((int) round(1 / AmazonShare::COMPLAINT_RATE)) }}).</li>
                </ul>
                <p class="mt-2">Sign-in and account emails are never stopped by it. Spam reports can take days to arrive, so for those the rule protects the next send more than the one going out.</p>
            </div>
            <div>
                <h3>Returned-email notices</h3>
                <p>Amazon SES tells an Amazon SNS topic about each email that came back or was reported as spam, and the topic tells the site. The site then stops writing by itself to an address whose email came back for good or whose reader reported it as spam (Emails → Never email).</p>
                <p class="mt-2">To set it up, save the topic's ARN (it starts with arn:aws:sns:), then add a subscription to that topic in Amazon SNS: protocol HTTPS, the address shown in part 2 as the endpoint, "raw message delivery" left off. With no topic saved, the site reads nothing from Amazon.</p>
            </div>
        </div>
    </x-filament::section>
</x-filament-panels::page>

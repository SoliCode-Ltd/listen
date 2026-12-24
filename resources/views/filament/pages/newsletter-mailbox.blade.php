{{--
    The help@ mailbox (part 1) and Amazon's sending service (part 2): App\Filament\Pages\NewsletterMailbox.
    Figures first, then the fields, then the long explanations, folded away.
--}}
@php
    use App\Filament\Pages\NeverEmailList;
    use App\Services\Newsletter\AmazonShare;
    use App\Support\Mail\SendingService;

    $sent = $this->emailsSent();
    $newsletters = $this->newsletterFigures();
    $notices = $this->noticeFigures();
    $label = 'text-sm text-gray-500 dark:text-gray-400';
    $number = 'mt-1 text-2xl font-semibold tabular-nums';
    $figure = $number.' text-gray-950 dark:text-white';
    $detail = 'mt-1 text-xs text-gray-500 dark:text-gray-400';
    $count = 'py-3 ps-1.5 text-end tabular-nums sm:ps-3';
@endphp
<x-filament-panels::page>
    <div class="flex flex-col gap-4" data-mailbox-overview>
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

        <dl class="flex flex-wrap items-center gap-x-8 gap-y-3">
            @foreach ($this->services() as $name => [$state, $tone])
                <div class="flex items-center gap-2" data-mailbox-service="{{ $name }}">
                    <dt class="{{ $label }}">{{ $name }}</dt>
                    <dd><x-filament::badge :color="$tone">{{ $state }}</x-filament::badge></dd>
                </div>
            @endforeach
        </dl>

        <x-filament::section>
            <x-slot name="heading">Emails sent</x-slot>
            <x-slot name="description">The last two columns split the 7 days by sender</x-slot>

            <div class="overflow-x-auto">
                <table class="w-full text-sm" data-emails-sent>
                    <thead class="border-b border-gray-200 text-[11px] text-gray-500 sm:text-xs dark:border-white/10 dark:text-gray-400">
                        <tr>
                            <td></td>
                            @foreach (['24 hours', '7 days', 'Amazon', 'Mailbox'] as $column)
                                <th scope="col" class="pb-2 ps-1.5 text-end font-medium whitespace-nowrap sm:ps-3">{{ $column }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                        @foreach ($sent['lines'] as $kind => $line)
                            <tr data-sent="{{ $kind }}">
                                <th scope="row" class="py-3 text-start text-gray-950 dark:text-white {{ $kind === 'all' ? 'font-semibold' : 'font-normal' }}">{{ $line['label'] }}</th>
                                <td class="{{ $count }} text-[13px] font-semibold text-gray-950 sm:text-lg dark:text-white">{{ $line['day'] }}</td>
                                <td class="{{ $count }} text-[13px] font-semibold text-gray-950 sm:text-lg dark:text-white">{{ $line['week'] }}</td>
                                <td class="{{ $count }} text-xs text-gray-500 sm:text-sm dark:text-gray-400">{{ $line['amazon'] }}</td>
                                <td class="{{ $count }} text-xs text-gray-500 sm:text-sm dark:text-gray-400">{{ $line['mailbox'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($sent['note'] !== null)
                <p class="mt-3 text-xs text-gray-500 dark:text-gray-400" data-sent-note>{{ $sent['note'] }}</p>
            @endif
        </x-filament::section>

        <div class="grid gap-4 xl:grid-cols-3">
            <x-filament::section>
                <x-slot name="heading">Newsletters through Amazon</x-slot>
                <x-slot name="description">Last 24 hours</x-slot>

                @if (is_string($newsletters))
                    <p class="text-sm text-gray-700 dark:text-gray-200" data-newsletter-state>{{ $newsletters }}</p>
                @else
                    <dl class="grid grid-cols-2 gap-x-6 gap-y-5">
                        <div class="min-w-0" data-figure="newsletters-sent">
                            <dt class="{{ $label }}">Sent</dt>
                            <dd class="{{ $figure }}">{{ number_format($newsletters['sent']) }}</dd>
                            <dd class="{{ $detail }}">of {{ number_format($newsletters['limit']) }}</dd>
                        </div>
                        <div class="min-w-0" data-figure="newsletters-waiting">
                            <dt class="{{ $label }}">Waiting</dt>
                            <dd class="{{ $figure }}">{{ number_format($newsletters['waiting']) }}</dd>
                            <dd class="{{ $detail }}">to go out</dd>
                        </div>
                    </dl>
                @endif
            </x-filament::section>

            <x-filament::section class="xl:col-span-2">
                <x-slot name="heading">Returned-email notices</x-slot>
                <x-slot name="description">All email through Amazon, last 7 days</x-slot>

                @if (is_string($notices))
                    <p class="text-sm text-gray-700 dark:text-gray-200" data-notices-state>{{ $notices }}</p>
                @else
                    <dl class="grid grid-cols-2 gap-x-6 gap-y-5 lg:grid-cols-4">
                        <div class="min-w-0" data-figure="returned">
                            <dt class="{{ $label }}">Came back for good</dt>
                            <dd class="{{ $figure }}">{{ number_format($notices['permanent']) }}</dd>
                            <dd class="{{ $detail }}">Address not working</dd>
                        </div>
                        <div class="min-w-0" data-figure="spam">
                            <dt class="{{ $label }}">Spam reports</dt>
                            <dd class="{{ $notices['complaints'] > 0 ? $number.' text-danger-600 dark:text-danger-400' : $figure }}">{{ number_format($notices['complaints']) }}</dd>
                            <dd class="{{ $detail }}">Reader pressed "spam"</dd>
                        </div>
                        <div class="min-w-0" data-figure="returned-for-now">
                            <dt class="{{ $label }}">Came back for now</dt>
                            <dd class="{{ $figure }}">{{ number_format($notices['temporary']) }}</dd>
                            <dd class="{{ $detail }}">Full inbox or auto-reply</dd>
                        </div>
                        <div class="min-w-0" data-figure="held">
                            <dt class="{{ $label }}">Addresses held</dt>
                            <dd class="{{ $figure }}">{{ number_format($notices['held']) }}</dd>
                            <dd class="{{ $detail }}">In all. <a href="{{ NeverEmailList::getUrl() }}" class="font-medium text-primary-600 hover:underline dark:text-primary-400">See the list</a></dd>
                        </div>
                    </dl>
                    <p class="mt-5 text-xs text-gray-500 dark:text-gray-400" data-notices-last>
                        The site is reading Amazon's notices.
                        @if ($notices['last'] !== null)
                            Last notice: {{ $notices['last'] }}.
                        @endif
                        @if ($notices['other'] > 0)
                            {{ number_format($notices['other']) }} other {{ $notices['other'] === 1 ? 'notice' : 'notices' }} in these 7 days.
                        @endif
                    </p>
                @endif
            </x-filament::section>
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

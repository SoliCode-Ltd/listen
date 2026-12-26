<?php

namespace Tests\Feature;

use App\Filament\Resources\ExpenseResource;
use App\Filament\Resources\ExpenseResource\Pages\CreateExpense;
use App\Filament\Resources\ExpenseResource\Pages\EditExpense;
use App\Filament\Resources\ExpenseResource\Pages\ListExpenses;
use App\Filament\Widgets\YourAds;
use App\Models\Expense;
use App\Models\MemberSource;
use App\Models\SiteSetting;
use App\Models\User;
use App\Support\Acquisition\Channels;
use App\Support\Billing\AdsAtAGlance;
use App\Support\Billing\AdSpendFeed;
use App\Support\Billing\MetaAdSpend;
use App\Support\Billing\MonthlyProfit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/**
 * Billing → Spending → "Automatic Facebook ads spend" (App\Support\Billing\MetaAdSpend): the
 * site keeps a key that may only read the Facebook ad account and asks it for its cost, a day
 * and a campaign at a time, when the owner saves the key and every three hours after. What it
 * answers is kept as spending and shows in "Your ads"; a cost typed in by hand for the same
 * days is never counted beside it; and the key is never shown, logged or put in an address.
 */
class MetaAdSpendTest extends TestCase
{
    use RefreshDatabase;

    private const ACCOUNT = '123456789012345';

    private const KEY = 'EAABsbCS1iHgBOZAq7ZCk4fXw0u9t2ZBRmP3nYhL6dVcGJ8eK1oTzN5yQxW4aUiD7sFvE2lMgHbC9jRpO0kXnYt3ZAwq6ZBe8rTuIoPaSdFgHjKlZxCvBnM1Q2W3E4R5T6Y7U8I9O0P';

    private User $admin;

    /** What the pretended Facebook answers with: the ad account, then each page of its cost. */
    private array $facebook = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        // Sunday 27 December 2026, 14:00 in Cairo.
        Carbon::setTestNow('2026-12-27 12:00:00');
        SiteSetting::set('pricing_exchange_rate_EGP', '50', 'billing');
        $this->admin = User::factory()->create(['is_admin' => true, 'created_at' => '2026-01-01 00:00:00']);
        $this->facebook = ['account' => ['account_id' => self::ACCOUNT, 'name' => 'Listen Ads', 'currency' => 'USD', 'timezone_name' => 'Africa/Cairo', 'id' => 'act_'.self::ACCOUNT], 'pages' => [[]]];

        Http::fake(function (Request $request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            if (isset($this->facebook['error'])) {
                return Http::response(['error' => $this->facebook['error']], $this->facebook['status'] ?? 400);
            }
            if (! str_contains($request->url(), '/insights')) {
                return Http::response($this->facebook['account']);
            }
            // Pages are asked for by their place: "p1" is the second page, and so on.
            $page = isset($query['after']) ? (int) substr((string) $query['after'], 1) : 0;
            $more = isset($this->facebook['pages'][$page + 1]);

            return Http::response(['data' => $this->facebook['pages'][$page] ?? [], 'paging' => array_filter([
                'cursors' => ['before' => 'p'.$page, 'after' => 'p'.($page + 1)],
                // Facebook's own address for the next page carries the key: it must never be followed.
                'next' => $more ? 'https://graph.facebook.com/v27.0/act_'.self::ACCOUNT.'/insights?access_token='.self::KEY.'&after=p'.($page + 1) : null,
            ])]);
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** A campaign's day as Facebook answers it. */
    private function day(string $day, string $spend, string $campaign = '120210000000000001', string $name = 'Pronunciation video'): array
    {
        return ['campaign_id' => $campaign, 'campaign_name' => $name, 'spend' => $spend, 'impressions' => '444', 'clicks' => '12',
            'account_currency' => 'USD', 'date_start' => $day, 'date_stop' => $day];
    }

    private function answers(array ...$pages): void
    {
        unset($this->facebook['error'], $this->facebook['status']);
        $this->facebook['pages'] = $pages === [] ? [[]] : $pages;
    }

    private function refuses(int $code, string $message, int $subcode = 0, int $status = 400): void
    {
        $this->facebook['error'] = array_filter(['message' => $message, 'type' => 'OAuthException', 'code' => $code, 'error_subcode' => $subcode, 'fbtrace_id' => 'A1b2C3']);
        $this->facebook['status'] = $status;
    }

    private function connect(): void
    {
        MetaAdSpend::keep(self::KEY, self::ACCOUNT);
    }

    private function ask(bool $ownersClick = false): array
    {
        return app(MetaAdSpend::class)->fetch($ownersClick);
    }

    private function typed(string $day, float $amount, ?string $until = null, string $network = Channels::META_ADS): Expense
    {
        return Expense::query()->create(['category' => Expense::ADS, 'label' => 'Facebook ad', 'amount_minor' => (int) round($amount * 100), 'currency' => 'USD',
            'spent_on' => $day, 'meta' => array_filter([AdsAtAGlance::NETWORK => $network, AdsAtAGlance::UNTIL => $until])]);
    }

    private function facebookBoxes(string $period): array
    {
        return collect(app(AdsAtAGlance::class)->figures($period)['networks'])->firstWhere('key', Channels::META_ADS) ?? [];
    }

    private function fromFacebook(): Collection
    {
        return Expense::query()->where('source', Expense::SOURCE_META_ADS)->orderBy('spent_on')->orderBy('reference')->get();
    }

    public function test_the_key_is_kept_encrypted_and_only_a_real_key_and_account_number_are_taken(): void
    {
        foreach ([['', '12ab'], [self::KEY, 'Listen Ads'], [self::KEY, '']] as [$key, $account]) {
            try {
                MetaAdSpend::keep($key, $account);
                $this->fail('Taken: '.$account);
            } catch (InvalidArgumentException $refused) {
                $this->assertStringContainsString('digits only', $refused->getMessage());
            }
        }
        try {
            MetaAdSpend::keep('', self::ACCOUNT);
            $this->fail('Taken without a key.');
        } catch (InvalidArgumentException $refused) {
            $this->assertStringContainsString('Paste the key', $refused->getMessage());
        }
        foreach (['a key with spaces in it, forty characters long or more', 'short', '<script>'.str_repeat('a', 60)] as $notAKey) {
            try {
                MetaAdSpend::keep($notAKey, self::ACCOUNT);
                $this->fail('Taken: '.$notAKey);
            } catch (InvalidArgumentException $refused) {
                $this->assertStringContainsString('does not look like a key', $refused->getMessage());
            }
        }
        $this->assertFalse(MetaAdSpend::connected());
        $this->assertSame(0, SiteSetting::query()->where('key', MetaAdSpend::KEY_SETTING)->count());

        // The number as it is copied, with its prefix and spaces.
        MetaAdSpend::keep('  '.self::KEY."\n", ' act_1234 5678-9012345 ');
        $this->assertTrue(MetaAdSpend::connected());
        $this->assertSame(self::ACCOUNT, MetaAdSpend::account());
        $this->assertSame(self::KEY, MetaAdSpend::key());
        $stored = (string) SiteSetting::query()->where('key', MetaAdSpend::KEY_SETTING)->value('value');
        $this->assertStringNotContainsString(self::KEY, $stored);
        $this->assertStringNotContainsString(substr(self::KEY, 10, 30), json_encode(SiteSetting::query()->pluck('value')));

        // An empty key leaves the one kept; the number can be corrected on its own.
        MetaAdSpend::keep('', '999999999999');
        $this->assertSame(self::KEY, MetaAdSpend::key());
        $this->assertSame('999999999999', MetaAdSpend::account());

        MetaAdSpend::forget();
        $this->assertNull(MetaAdSpend::key());
        $this->assertFalse(MetaAdSpend::connected());
        $this->assertSame('999999999999', MetaAdSpend::account());
        Http::assertNothingSent();
    }

    public function test_asking_keeps_each_campaigns_day_as_spending_with_the_key_in_a_header_only(): void
    {
        $this->connect();
        $this->answers([
            $this->day('2026-12-26', '4.83'),
            $this->day('2026-12-27', '0.57'),
            $this->day('2026-12-27', '1.20', '120210000000000002', 'Second ad'),
            // Shown but nothing charged: no spending line.
            $this->day('2026-12-25', '0'),
        ]);

        $found = $this->ask();

        $this->assertSame(['2026-09-29', '2026-12-27', 3, 3, 0, 2, 660, 'USD', 0], [$found['from'], $found['to'], $found['kept'], $found['changed'], $found['removed'], $found['days'], $found['total_minor'], $found['currency'], $found['typed_removed']]);
        $lines = $this->fromFacebook();
        $this->assertSame([
            ['meta_ads:'.self::ACCOUNT.':2026-12-26:120210000000000001', '2026-12-26', 483, 'USD', 'Facebook / Instagram ads · Pronunciation video'],
            ['meta_ads:'.self::ACCOUNT.':2026-12-27:120210000000000001', '2026-12-27', 57, 'USD', 'Facebook / Instagram ads · Pronunciation video'],
            ['meta_ads:'.self::ACCOUNT.':2026-12-27:120210000000000002', '2026-12-27', 120, 'USD', 'Facebook / Instagram ads · Second ad'],
        ], $lines->map(fn (Expense $line): array => [$line->reference, $line->spent_on->format('Y-m-d'), $line->amount_minor, $line->currency, $line->label])->all());
        $first = $lines->first();
        $this->assertSame([Expense::ADS, false, true, Channels::META_ADS], [$first->category, $first->repeats_monthly, $first->isAutomatic(), AdsAtAGlance::networkOf($first)]);
        $this->assertSame(['network' => 'meta_ads', 'account' => self::ACCOUNT, 'campaign_id' => '120210000000000001', 'clicks' => 12, 'impressions' => 444], $first->meta);
        // It is this month's advertising in the profit too.
        $this->assertSame(660, (int) (MonthlyProfit::expensesByMonth()['2026-12'][Expense::ADS]['USD'] ?? 0));

        // Two questions: the ad account, then its cost. The key goes in a header, never in an address.
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && str_starts_with($request->url(), 'https://graph.facebook.com/v27.0/act_'.self::ACCOUNT.'?')
            && $request->hasHeader('Authorization', 'Bearer '.self::KEY));
        Http::assertSent(function (Request $request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return str_contains($request->url(), '/v27.0/act_'.self::ACCOUNT.'/insights?')
                && $request->hasHeader('Authorization', 'Bearer '.self::KEY)
                && [$query['level'], $query['time_increment'], $query['limit']] === ['campaign', '1', '500']
                && json_decode($query['time_range'], true) === ['since' => '2026-09-29', 'until' => '2026-12-27']
                && $query['fields'] === 'campaign_id,campaign_name,spend,impressions,clicks,account_currency';
        });
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'access_token') || str_contains($request->url(), self::KEY) || str_contains((string) $request->body(), self::KEY));

        // What it found is kept for the page: nothing of it is the key.
        $state = MetaAdSpend::state();
        $this->assertSame(['id' => self::ACCOUNT, 'name' => 'Listen Ads', 'currency' => 'USD', 'zone' => 'Africa/Cairo'], $state['account']);
        $this->assertSame(['2026-09-29', '2026-09-29', '2026-12-27', 3, 660, 'USD'], [$state['covered_from'], $state['last']['from'], $state['last']['to'], $state['last']['rows'], $state['last']['total_minor'], $state['last']['currency']]);
        $this->assertTrue(MetaAdSpend::arriving());
        $this->assertStringNotContainsString(self::KEY, json_encode($state));
    }

    public function test_a_long_answer_is_read_page_by_page_by_its_place_never_by_the_address_facebook_hands_back(): void
    {
        $this->connect();
        $this->answers(
            [$this->day('2026-12-24', '5.00'), $this->day('2026-12-25', '5.00')],
            [$this->day('2026-12-26', '4.83')],
            [$this->day('2026-12-27', '0.57')],
        );

        $found = $this->ask();

        $this->assertSame([4, 1540], [$found['kept'], $found['total_minor']]);
        // The ad account, then three pages.
        Http::assertSentCount(4);
        foreach (['p1', 'p2'] as $place) {
            Http::assertSent(function (Request $request) use ($place): bool {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

                return ($query['after'] ?? null) === $place && $request->hasHeader('Authorization', 'Bearer '.self::KEY);
            });
        }
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'access_token') || str_contains($request->url(), self::KEY));
    }

    public function test_asked_again_only_what_changed_is_written_and_a_day_taken_back_is_removed(): void
    {
        $this->connect();
        $this->answers([$this->day('2026-10-05', '9.00'), $this->day('2026-12-25', '5.00'), $this->day('2026-12-26', '4.83'), $this->day('2026-12-27', '0.57')]);
        $this->ask();
        $untouched = $this->fromFacebook()->firstWhere('amount_minor', 483)->updated_at;

        // Three hours later: today's cost grew, the 25th was taken back, and October is no longer asked for.
        Carbon::setTestNow('2026-12-27 15:00:00');
        $this->answers([$this->day('2026-12-26', '4.83'), $this->day('2026-12-27', '2.10')]);
        $found = $this->ask();

        // The last 35 days again: from 23 November.
        $this->assertSame(['2026-11-23', '2026-12-27', 2, 1, 1, 693], [$found['from'], $found['to'], $found['kept'], $found['changed'], $found['removed'], $found['total_minor']]);
        $this->assertSame(['2026-10-05' => 900, '2026-12-26' => 483, '2026-12-27' => 210], $this->fromFacebook()->mapWithKeys(fn (Expense $line): array => [$line->spent_on->format('Y-m-d') => $line->amount_minor])->all());
        $this->assertTrue($untouched->equalTo($this->fromFacebook()->firstWhere('amount_minor', 483)->updated_at));
        // Its own figures still stand from the first day ever read.
        $this->assertSame('2026-09-29', MetaAdSpend::coveredFrom());

        // After a long silence it reads from the last day it sent, so no day is left out.
        Carbon::setTestNow('2027-03-01 12:00:00');
        $this->answers([$this->day('2027-02-27', '3.00')]);
        $this->assertSame(['2026-12-27', '2027-03-01'], array_values(array_intersect_key($this->ask(), ['from' => 1, 'to' => 1])));
    }

    public function test_an_answer_with_no_cost_at_all_for_days_that_hold_some_changes_nothing(): void
    {
        $this->connect();
        $this->answers([$this->day('2026-12-26', '4.83'), $this->day('2026-12-27', '0.57')]);
        $this->ask();

        Carbon::setTestNow('2026-12-27 15:00:00');
        $this->answers([]);
        try {
            $this->ask();
            $this->fail('An empty answer was taken.');
        } catch (RuntimeException $refused) {
            $this->assertStringContainsString('no cost at all for 23 Nov 2026 to 27 Dec 2026', $refused->getMessage());
        }
        $this->assertSame(2, $this->fromFacebook()->count());
        $this->assertSame('empty', MetaAdSpend::failure()['kind']);
        // One odd answer is not silence: its cost still counts as arriving.
        $this->assertTrue(MetaAdSpend::arriving());

        // With nothing held, an ad account that never spent is simply empty.
        Expense::query()->delete();
        $this->assertSame([0, 0], array_values(array_intersect_key($this->ask(), ['kept' => 1, 'total_minor' => 1])));
        $this->assertNull(MetaAdSpend::failure());
    }

    public function test_a_refusal_is_told_apart_by_facebooks_code_and_said_without_the_key(): void
    {
        Log::spy();
        $this->connect();
        $this->answers([$this->day('2026-12-27', '0.57')]);
        $this->ask();

        // Busy: nothing has stopped, and nothing is written to the log.
        Carbon::setTestNow('2026-12-27 15:00:00');
        $this->refuses(17, 'User request limit reached', 2446079);
        $this->assertSame(['failed'], array_keys(app(MetaAdSpend::class)->sync()));
        $this->assertSame('busy', MetaAdSpend::failure()['kind']);
        $this->assertTrue(MetaAdSpend::arriving());
        $this->assertStringContainsString('Its cost arrives by itself, last 3 hours ago.', MetaAdSpend::standing());
        Log::shouldNotHaveReceived('warning');

        // The key ended: said in plain words and Facebook's own, with its code, and never the key (even if Facebook repeats it).
        $this->refuses(190, 'Error validating access token '.self::KEY.': The session has been invalidated.', 460, 401);
        try {
            $this->ask();
            $this->fail('A refused key was taken.');
        } catch (RuntimeException $refused) {
            $this->assertStringContainsString('Facebook does not accept the key', $refused->getMessage());
            $this->assertStringContainsString('Error validating access token [the key]: The session has been invalidated." (code 190)', $refused->getMessage());
            $this->assertStringNotContainsString(self::KEY, $refused->getMessage());
        }
        $this->assertSame('key', MetaAdSpend::failure()['kind']);
        $this->assertStringNotContainsString(self::KEY, json_encode(MetaAdSpend::state()));
        $this->assertFalse(MetaAdSpend::arriving());
        $this->assertStringContainsString('Its cost stopped arriving 3 hours ago: Facebook no longer accepts the key.', MetaAdSpend::standing());
        // Said once in the log, without the key, and not again while it stays the same.
        app(MetaAdSpend::class)->sync();
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $line): bool => str_contains($line, 'Facebook ad cost was not read') && ! str_contains($line, self::KEY));
        // What already arrived stays.
        $this->assertSame(1, $this->fromFacebook()->count());

        foreach ([[200, 0, 'permission', 'may not read this ad account'], [10, 0, 'permission', 'ads_read'], [100, 33, 'account', 'does not know this ad account number'],
            [100, 0, 'refused', 'Facebook refused the question'], [2, 0, 'busy', 'busy']] as [$code, $subcode, $kind, $words]) {
            $this->refuses($code, 'Its own words', $subcode);
            $result = app(MetaAdSpend::class)->sync();
            $this->assertSame($kind, MetaAdSpend::failure()['kind'], (string) $code);
            $this->assertStringContainsString($words, $result['failed']);
            $this->assertStringContainsString('Facebook said: "Its own words" (code '.$code.')', $result['failed']);
        }

        // An answer that is no answer, and a server that is down.
        $this->facebook['error'] = [];
        $this->facebook['status'] = 503;
        $this->assertStringContainsString('busy', app(MetaAdSpend::class)->sync()['failed']);
        $this->assertSame('busy', MetaAdSpend::failure()['kind']);

        // Answered again: nothing is held against it.
        $this->answers([$this->day('2026-12-27', '0.80')]);
        $this->ask();
        $this->assertNull(MetaAdSpend::failure());
        $this->assertTrue(MetaAdSpend::arriving());
    }

    public function test_the_boxes_show_facebooks_own_cost_and_a_day_it_spent_nothing_as_nothing(): void
    {
        $member = User::factory()->create(['created_at' => '2026-12-27 09:00:00']);
        MemberSource::query()->create(['user_id' => $member->id, 'signed_up_in' => MemberSource::SIGNED_UP_WEB, 'channel' => Channels::META_ADS, 'detail' => 'Facebook / Instagram ads']);

        // Google Ads is charged in pounds: the whole is added up in them.
        AdSpendFeed::keep(['account' => '123-456-7890', 'currency' => 'EGP', 'from' => '2026-12-26', 'to' => '2026-12-28', 'rows' => array_map(
            fn (string $day): array => ['date' => $day, 'campaign_id' => '9', 'campaign' => 'Gulf', 'cost_micros' => 500_000_000, 'clicks' => 40, 'impressions' => 900, 'conversions' => 3],
            ['2026-12-26', '2026-12-27', '2026-12-28'])]);

        // No key: as before, a cost nobody typed in is never shown as nothing.
        $before = $this->facebookBoxes('today');
        $this->assertNull($before['spent']);
        $this->assertSame('Not typed in', $before['missing']);
        $this->assertStringContainsString('Or let it arrive by itself: "Automatic Facebook ads spend".', $before['how']);

        $this->connect();
        $this->answers([$this->day('2026-12-26', '4.83'), $this->day('2026-12-27', '0.57')]);
        $this->ask();

        $today = $this->facebookBoxes('today');
        $this->assertSame(['$0.57', '1', '$0.57 each', 'USD'], [$today['spent'], $today['sign_ups'], $today['per_sign_up'], $today['currency']]);
        $this->assertSame('Its cost arrives by itself, last 1 second ago.', preg_replace('/last .* ago/', 'last 1 second ago', $today['how']));
        $this->assertSame(['spent' => 'E£28.50', 'per_sale' => null], $today['about']);
        $this->assertSame('$4.83', $this->facebookBoxes('yesterday')['spent']);
        // Seven days ending yesterday: only the 26th had a cost.
        $this->assertSame(['$4.83', '$0.69 a day'], array_values(array_intersect_key($this->facebookBoxes('week'), ['spent' => 1, 'spent_a_day' => 1])));
        $notes = implode(' ', app(AdsAtAGlance::class)->figures('today')['notes']);
        $this->assertStringContainsString('Today is not over', $notes);
        $this->assertStringContainsString('and Facebook\'s what it had reported by 14:00', $notes);
        $this->assertStringNotContainsString('counts its days', $notes);

        // A day Facebook answers for with no line is a day it spent nothing, and is said so.
        Expense::query()->where('source', Expense::SOURCE_META_ADS)->whereDate('spent_on', '2026-12-26')->delete();
        $yesterday = $this->facebookBoxes('yesterday');
        $this->assertSame('$0.00', $yesterday['spent']);
        $this->assertStringNotContainsString('without the cost of', implode(' ', app(AdsAtAGlance::class)->figures('yesterday')['notes']));
        Livewire::actingAs($this->admin)->test(YourAds::class)->call('show', 'yesterday')->assertSee('$0.00')->assertDontSee('Not typed in')->assertDontSee('Not arriving');

        // More than a day without an answer: it has stopped, and nothing is shown as spent nothing.
        Carbon::setTestNow('2026-12-28 15:00:00');
        $stopped = $this->facebookBoxes('today');
        $this->assertNull($stopped['spent']);
        $this->assertSame('Not arriving', $stopped['missing']);
        $this->assertStringContainsString('Its cost stopped arriving 1 day ago. "Automatic Facebook ads spend" on the Spending page shows why.', $stopped['how']);
        $member2 = User::factory()->create(['created_at' => '2026-12-28 09:00:00']);
        MemberSource::query()->create(['user_id' => $member2->id, 'signed_up_in' => MemberSource::SIGNED_UP_WEB, 'channel' => Channels::META_ADS, 'detail' => 'Facebook / Instagram ads']);
        $this->assertStringContainsString('without the cost of Facebook / Instagram ads, which is not arriving for these days', implode(' ', app(AdsAtAGlance::class)->figures('today')['notes']));
        Livewire::actingAs($this->admin)->test(YourAds::class)->call('show', 'today')->assertSee('Not arriving');

        // An ad account that counts its days elsewhere says so.
        $this->facebook['account']['timezone_name'] = 'America/Los_Angeles';
        $this->answers([$this->day('2026-12-28', '1.00')]);
        $this->ask();
        $this->assertStringContainsString('Facebook counts its days in its ad account\'s own time (America/Los_Angeles)', implode(' ', app(AdsAtAGlance::class)->figures('week')['notes']));
    }

    public function test_an_ad_account_with_no_cost_yet_is_shown_in_the_currency_facebook_says_it_is_charged_in(): void
    {
        SiteSetting::set('pricing_exchange_rate_SAR', '3.75', 'billing');
        $this->facebook['account']['currency'] = 'SAR';
        $this->connect();
        $this->answers([]);
        $this->ask();

        $this->assertSame(0, Expense::query()->count());
        $week = $this->facebookBoxes('week');
        $this->assertSame(['SAR', 'SAR 0.00', null], [$week['currency'], $week['spent'], $week['per_sale']]);
        $this->assertStringContainsString('Its cost arrives by itself', $week['how']);
    }

    public function test_a_cost_typed_in_by_hand_is_never_counted_beside_facebooks_own(): void
    {
        $this->actingAs($this->admin);
        // Typed before the key was kept: the running ad's week, an old week, and one that reaches into the days read.
        $week = $this->typed('2026-12-26', 35, '2027-01-01');
        $old = $this->typed('2026-08-01', 20, '2026-08-07');
        $reaching = $this->typed('2026-09-25', 11, '2026-10-05');
        $tiktok = $this->typed('2026-12-26', 9, null, Channels::TIKTOK_ADS);
        $this->answers([$this->day('2026-12-26', '4.83'), $this->day('2026-12-27', '0.57')]);

        // Before the button is pressed, the dialog says what will give way and what is left.
        Livewire::test(ListExpenses::class)
            ->mountAction('metaAdSpend')
            ->assertMountedActionModalSee('1 line, $35.00 (26 Dec 2026 to 1 Jan 2027). "Save and look" removes it once Facebook has answered')
            ->assertMountedActionModalSee('Left as it is, because it begins before the days Facebook is asked for: 1 line, $11.00 (25 Sep 2026 to 5 Oct 2026)');
        Http::assertNothingSent();

        // Facebook says no: the key is kept, and nothing typed in is touched.
        $this->refuses(2, 'Service temporarily unavailable', 0, 500);
        Livewire::test(ListExpenses::class)
            ->callAction('metaAdSpend', data: ['key' => self::KEY, 'account' => self::ACCOUNT])
            ->assertNotified('Saved, but Facebook could not be read');
        $this->assertSame(4, Expense::query()->count());
        $this->assertTrue(MetaAdSpend::connected());

        // The timed asking is answered later: the owner's word stands, and the typed week gives way in the same writing.
        $this->answers([$this->day('2026-12-26', '4.83'), $this->day('2026-12-27', '0.57')]);
        $this->artisan('listen:meta-ad-spend')->assertSuccessful();
        $this->assertNull(Expense::query()->find($week->id));
        $this->assertNotNull(Expense::query()->find($old->id));
        $this->assertNotNull(Expense::query()->find($reaching->id));
        $this->assertNotNull(Expense::query()->find($tiktok->id));
        $this->assertSame(['$0.57', '$4.83'], [$this->facebookBoxes('today')['spent'], $this->facebookBoxes('yesterday')['spent']]);
        // December's advertising in the profit: Facebook's 5.40 and the other network's 9, not the typed 35 as well.
        $this->assertSame(1440, (int) (MonthlyProfit::expensesByMonth()['2026-12'][Expense::ADS]['USD'] ?? 0));

        // A line typed in later is not removed by the timed asking: it could not be typed in the first place.
        $this->assertArrayNotHasKey(Channels::META_ADS, ExpenseResource::networksToType());
        $this->assertArrayHasKey(Channels::TIKTOK_ADS, ExpenseResource::networksToType());
        Livewire::test(CreateExpense::class)
            ->fillForm(['category' => Expense::ADS, 'ad_network' => Channels::META_ADS, 'label' => 'Facebook', 'amount' => '5', 'currency' => 'USD', 'spent_on' => '2026-12-27'])
            ->call('create')
            ->assertHasFormErrors(['ad_network']);
        $this->assertSame(0, Expense::query()->where('label', 'Facebook')->count());
        // A tax on its invoice is typed with no network, and counts in the whole.
        Livewire::test(CreateExpense::class)
            ->fillForm(['category' => Expense::ADS, 'label' => 'Tax on the Facebook invoice', 'amount' => '0.75', 'currency' => 'USD', 'spent_on' => '2026-12-27'])
            ->call('create')
            ->assertHasNoFormErrors();

        // The old line keeps its network when it is edited, but cannot be moved onto Facebook's own days.
        $this->assertArrayHasKey(Channels::META_ADS, ExpenseResource::networksToType($old));
        Livewire::test(EditExpense::class, ['record' => $old->id])
            ->assertFormSet(['ad_network' => Channels::META_ADS])
            ->fillForm(['amount' => '21.00'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame([2100, Channels::META_ADS], [$old->fresh()->amount_minor, $old->fresh()->meta[AdsAtAGlance::NETWORK]]);
        Livewire::test(EditExpense::class, ['record' => $old->id])
            ->fillForm(['spent_on' => '2026-12-20', 'ad_until' => '2026-12-22'])
            ->call('save')
            ->assertHasFormErrors(['ad_network']);
        Livewire::test(EditExpense::class, ['record' => $old->id])
            ->fillForm(['ad_until' => '2026-10-01'])
            ->call('save')
            ->assertHasFormErrors(['ad_network']);

        // The key thrown away: the network can be typed again, but still not for the days that arrived.
        MetaAdSpend::forget();
        $this->assertArrayHasKey(Channels::META_ADS, ExpenseResource::networksToType());
        $this->assertTrue(MetaAdSpend::covers('2026-12-20', '2026-12-20'));
        $this->assertTrue(MetaAdSpend::covers('2026-09-01', '2026-09-29'));
        $this->assertFalse(MetaAdSpend::covers('2026-09-01', '2026-09-28'));
        $this->assertFalse(MetaAdSpend::covers('2026-12-28', '2027-01-03'));
        Livewire::test(CreateExpense::class)
            ->fillForm(['category' => Expense::ADS, 'ad_network' => Channels::META_ADS, 'label' => 'Facebook', 'amount' => '5', 'currency' => 'USD', 'spent_on' => '2026-12-27'])
            ->call('create')
            ->assertHasFormErrors(['ad_network']);
        Livewire::test(CreateExpense::class)
            ->fillForm(['category' => Expense::ADS, 'ad_network' => Channels::META_ADS, 'label' => 'Facebook', 'amount' => '5', 'currency' => 'USD', 'spent_on' => '2026-12-28', 'ad_until' => '2027-01-03'])
            ->call('create')
            ->assertHasNoFormErrors();
        $this->assertSame('Its cost arrived by itself up to 27 December 2026; no key is kept now.', MetaAdSpend::standing());
    }

    public function test_the_owners_own_saving_removes_the_typed_lines_only_when_facebook_answers(): void
    {
        $this->actingAs($this->admin);
        $week = $this->typed('2026-12-26', 35, '2027-01-01');
        $this->answers([$this->day('2026-12-26', '4.83'), $this->day('2026-12-27', '0.57')]);

        Livewire::test(ListExpenses::class)
            ->callAction('metaAdSpend', data: ['key' => self::KEY, 'account' => self::ACCOUNT])
            ->assertHasNoActionErrors()
            ->assertNotified('Saved. Facebook answered for Listen Ads');
        $this->assertNull(Expense::query()->find($week->id));
        $this->assertSame(2, $this->fromFacebook()->count());
        $this->assertArrayNotHasKey('typed_pending', MetaAdSpend::state());

        // The timed asking alone never removes a typed line (one that slipped in some other way stays, and is seen).
        $slipped = $this->typed('2026-12-27', 3);
        $this->artisan('listen:meta-ad-spend')->assertSuccessful();
        $this->assertNotNull(Expense::query()->find($slipped->id));
    }

    public function test_the_timed_asking_does_nothing_without_a_key_and_never_stops_the_schedule(): void
    {
        $this->artisan('listen:meta-ad-spend')->assertSuccessful();
        Http::assertNothingSent();
        $this->assertNull(app(MetaAdSpend::class)->sync());
        $this->assertSame([], MetaAdSpend::state());

        $this->connect();
        $this->refuses(190, 'The session has been invalidated', 460, 401);
        $this->artisan('listen:meta-ad-spend')->expectsOutputToContain('Not read: Facebook does not accept the key')->assertSuccessful();
        $this->assertSame(0, $this->fromFacebook()->count());

        $this->answers([$this->day('2026-12-27', '0.57')]);
        $this->artisan('listen:meta-ad-spend')->expectsOutputToContain('Facebook ad cost, 2026-09-29 to 2026-12-27: 1 campaign days, $0.57 (1 written, 0 removed).')->assertSuccessful();
        $this->assertSame(1, $this->fromFacebook()->count());

        // Every three hours, on a minute of its own.
        $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_contains((string) $event->command, 'listen:meta-ad-spend'));
        $this->assertSame('21 */3 * * *', $event?->expression);
    }

    public function test_another_ad_account_is_read_from_far_back_and_the_first_ones_lines_stay(): void
    {
        $this->connect();
        $this->answers([$this->day('2026-12-26', '4.83')]);
        $this->ask();

        Carbon::setTestNow('2027-01-20 12:00:00');
        MetaAdSpend::keep('', '555555555555');
        $this->facebook['account']['name'] = 'Second account';
        $this->answers([$this->day('2027-01-19', '2.00')]);
        $found = $this->ask();

        $this->assertSame(['2026-10-23', '2027-01-20', 'Second account'], [$found['from'], $found['to'], $found['account']['name']]);
        $this->assertSame(['meta_ads:'.self::ACCOUNT.':2026-12-26:120210000000000001', 'meta_ads:555555555555:2027-01-19:120210000000000001'], $this->fromFacebook()->pluck('reference')->all());
        $this->assertSame('2026-09-29', MetaAdSpend::coveredFrom());
    }

    public function test_the_admin_saves_the_key_on_the_spending_page_and_it_is_never_shown(): void
    {
        $this->actingAs($this->admin);

        // Opening the page, its boxes and the dialog asks Facebook nothing and writes nothing.
        $settings = SiteSetting::query()->count();
        Livewire::test(ListExpenses::class)
            ->assertDontSee('Facebook ads:')
            ->mountAction('metaAdSpend')
            ->assertMountedActionModalSee('It asks every three hours and changes nothing in the ad account')
            ->assertMountedActionModalSee('a tax or a fee added on its invoice is not in it')
            ->assertMountedActionModalSee('None yet.')
            ->assertMountedActionModalSee('Nothing yet.')
            ->assertMountedActionModalDontSee('Typed in by hand for the same days');
        Livewire::test(YourAds::class)->assertSee('Facebook / Instagram ads');
        Http::assertNothingSent();
        $this->assertSame($settings, SiteSetting::query()->count());

        // Without a key there is nothing to save; a number that is not one is said.
        Livewire::test(ListExpenses::class)
            ->callAction('metaAdSpend', data: ['account' => self::ACCOUNT])
            ->assertHasActionErrors(['key']);
        Livewire::test(ListExpenses::class)
            ->callAction('metaAdSpend', data: ['key' => self::KEY, 'account' => 'Listen Ads'])
            ->assertNotified('Not saved');
        $this->assertFalse(MetaAdSpend::connected());
        Http::assertNothingSent();

        $this->answers([$this->day('2026-12-26', '4.83'), $this->day('2026-12-27', '0.57')]);
        Livewire::test(ListExpenses::class)
            ->callAction('metaAdSpend', data: ['key' => self::KEY, 'account' => 'act_'.self::ACCOUNT])
            ->assertHasNoActionErrors()
            ->assertNotified('Saved. Facebook answered for Listen Ads')
            // The boxes above the list are worked out again at once, not on the next opening of the page.
            ->assertDispatched(YourAds::CHANGED);
        Livewire::test(YourAds::class)->dispatch(YourAds::CHANGED)->assertSee('Its cost arrives by itself');
        $this->assertTrue(MetaAdSpend::connected());
        $this->assertSame(2, $this->fromFacebook()->count());

        // Opened again: that a key is kept (never the key) and what Facebook last said.
        $page = Livewire::test(ListExpenses::class)
            ->assertSee('Facebook ads: its cost arrives by itself, last')
            ->mountAction('metaAdSpend')
            ->assertMountedActionModalSee('One is kept for ad account '.self::ACCOUNT.'. It is kept encrypted and is never shown.')
            ->assertMountedActionModalSee('A new key, to replace it')
            ->assertMountedActionModalSee('27 December 2026, 12:00 UTC: Listen Ads, charged in USD, days counted in Africa/Cairo time.')
            ->assertMountedActionModalSee('From 29 September 2026 to 27 December 2026: $5.40 in 2 campaign days. Facebook\'s own figures stand from 29 September 2026 on.');
        $this->assertStringNotContainsString(self::KEY, $page->html());
        $this->assertStringNotContainsString(substr(self::KEY, 20, 40), $page->html());

        // Looking again needs no key; a refusal is shown in the dialog afterwards, still without it.
        $this->refuses(190, 'The session has been invalidated', 460, 401);
        Livewire::test(ListExpenses::class)
            ->callAction('metaAdSpend', data: ['account' => self::ACCOUNT])
            ->assertHasNoActionErrors()
            ->assertNotified('Saved, but Facebook could not be read');
        $page = Livewire::test(ListExpenses::class)
            ->assertSee('Facebook ads: its cost stopped arriving')
            ->mountAction('metaAdSpend')
            ->assertMountedActionModalSee('Not read on 27 December 2026, 12:00 UTC: Facebook does not accept the key');
        $this->assertStringNotContainsString(self::KEY, $page->html());

        // The lines that arrived can be removed here but not rewritten, and are found by how they were kept.
        $line = $this->fromFacebook()->first();
        $this->assertFalse(ExpenseResource::canEdit($line));
        $this->get(ExpenseResource::getUrl('edit', ['record' => $line]))->assertForbidden();
        Livewire::test(ListExpenses::class)->filterTable('source', Expense::SOURCE_META_ADS)->assertCanSeeTableRecords($this->fromFacebook())->assertCountTableRecords(2);

        // The key can be thrown away from the same dialog; what arrived stays.
        Livewire::test(ListExpenses::class)
            ->callAction([['name' => 'metaAdSpend'], ['name' => 'forgetFacebookKey']])
            ->assertNotified('The key was thrown away.')
            ->assertDispatched(YourAds::CHANGED);
        $this->assertFalse(MetaAdSpend::connected());
        $this->assertSame(2, $this->fromFacebook()->count());

        // Anyone else never reaches the page.
        $this->actingAs(User::factory()->create());
        $this->get('/admin/spending')->assertForbidden();
    }
}

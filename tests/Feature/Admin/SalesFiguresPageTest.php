<?php

namespace Tests\Feature\Admin;

use App\Filament\Pages\SalesFigures;
use App\Models\AudioGeneration;
use App\Models\User;
use App\Support\Billing\SalesFiguresReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Billing → Sign-up and sales figures: the totals an ads review asks for, from the site's own
 * database, as plain text in the admin. Totals only, in Cairo days and US dollars; admins and
 * test members are left out; only admins can open it.
 */
class SalesFiguresPageTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    /** @var array<string, User> */
    private array $members = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-22 12:00:00', 'UTC'));
        config(['services.voice_ratings.test_members' => '']);
        $this->admin = User::factory()->create(['is_admin' => true, 'name' => 'The Owner']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function member(string $key, ?string $country, string $joined, ?string $adClick = null): User
    {
        $user = User::factory()->create(['name' => 'Member '.$key, 'email' => $key.'@members.test']);
        DB::table('users')->where('id', $user->id)->update(['country_code' => $country, 'created_at' => $joined, 'ads_click_id' => $adClick]);

        return $this->members[$key] = $user;
    }

    /** What the site kept, at sign-up, of where the member came from. */
    private function cameFrom(User $user, string $channel, ?string $campaign = null, string $at = '2026-11-21 00:00:00'): void
    {
        DB::table('member_sources')->insert(['user_id' => $user->id, 'signed_up_in' => 'web', 'channel' => $channel, 'campaign' => $campaign,
            'landing_path' => '/ar', 'came_at' => $at, 'visits' => 1, 'created_at' => $at, 'updated_at' => $at]);
    }

    private function pay(?User $user, string $reference, string $method, int $minor, string $currency, string $at, string $description, ?string $card = null, int $refunded = 0): void
    {
        DB::table('payments')->insert(['user_id' => $user?->id, 'reference' => $reference, 'method' => $method, 'card_country' => $card, 'amount_minor' => $minor,
            'refunded_minor' => $refunded, 'currency' => $currency, 'description' => $description, 'paid_at' => $at, 'created_at' => $at, 'updated_at' => $at]);
    }

    private function seedSales(): void
    {
        $saudi = $this->member('saudi', 'SA', '2026-12-05 10:00:00');
        $kuwait = $this->member('kuwait', 'KW', '2026-12-05 21:30:00', 'click-k');
        $egypt = $this->member('egypt', 'EG', '2026-11-25 09:00:00', 'click-b');
        $algeria = $this->member('algeria', 'DZ', '2026-12-13 12:00:00');
        $american = $this->member('american', 'US', '2026-10-02 08:00:00');
        $this->member('nowhere', null, '2026-12-16 23:30:00');

        // The source record decides: an ad for the Saudi and the Algerian, a search for the Kuwaiti
        // (whose click id was only kept at checkout). The Egyptian has no record, only a click id.
        $this->cameFrom($saudi, 'google_ads', 'Google Ads campaign 111');
        $this->cameFrom($kuwait, 'search', null, '2026-12-05 21:30:00');
        $this->cameFrom($algeria, 'google_ads', 'Google Ads campaign 222', '2026-12-13 12:00:00');

        $this->pay($saudi, 'charge:1', 'card', 7500, 'SAR', '2026-12-05 11:00:00', 'Subscription creation', 'SA');             // $20, the same day
        $this->pay($saudi, 'charge:2', 'card', 3750, 'SAR', '2026-12-10 11:00:00', 'Listen Extra Credits (10 minutes)', 'SA'); // $10 of extra credits
        $this->pay($kuwait, 'charge:3', 'apple_pay', 9210, 'KWD', '2026-12-08 21:30:00', 'Subscription creation', 'KW');       // 9.210 dinars = $30
        $this->pay($egypt, 'manual:1', 'instapay', 52350, 'EGP', '2026-12-01 09:00:00', 'Creator');                            // $10, by hand
        $this->pay($american, 'charge:4', 'card', 2000, 'USD', '2026-10-03 08:00:00', 'Subscription creation', 'US');
        $this->pay($american, 'charge:5', 'card', 2000, 'USD', '2026-11-03 08:00:00', 'Subscription update', 'US');
        $this->pay(null, 'charge:6', 'card', 1500, 'USD', '2026-12-09 08:00:00', 'Subscription creation', 'GB');               // a deleted account
        $this->pay($kuwait, 'charge:7', 'card', 1000, 'USD', '2026-12-09 09:00:00', 'Subscription update', 'KW', 1000);        // refunded in full
        $this->pay($this->admin, 'charge:8', 'card', 99900, 'USD', '2026-12-10 09:00:00', 'Subscription creation', 'GB');      // the admin's own: left out

        $voice = AudioGeneration::create(['user_id' => $saudi->id, 'input_text' => 'A text.', 'source_language' => 'ar', 'target_language' => 'ar',
            'voice_tier' => 'standard', 'voice_name' => 'ar-XA-Wavenet-A', 'translate' => false, 'status' => 'done', 'duration_seconds' => 120]);
        $voice->forceFill(['created_at' => '2026-12-05 10:30:00'])->saveQuietly();
    }

    public function test_the_figures_add_up_in_dollars_by_country_with_refunds_and_staff_left_out(): void
    {
        $this->seedSales();

        $lines = SalesFiguresReport::lines('2026-12-22');
        $text = implode("\n", $lines);

        // Paid orders by sign-up country: orders, money, new, repeat, extra credits, by card, by hand.
        $this->assertContains('SA | 2 | $30 | 1 | $20 | 1 | $10 | 1 | $10 | 2 | 0', $lines);
        $this->assertContains('KW | 1 | $30 | 1 | $30 | 0 | $0 | 0 | $0 | 1 | 0', $lines);       // dinars have three decimals
        $this->assertContains('EG | 1 | $10 | 1 | $10 | 0 | $0 | 0 | $0 | 0 | 1', $lines);       // paid by hand
        $this->assertContains('US | 2 | $40 | 1 | $20 | 1 | $20 | 0 | $0 | 2 | 0', $lines);
        $this->assertContains('DZ (none) | 0 | $0 | 0 | $0 | 0 | $0 | 0 | $0 | 0 | 0', $lines);
        $this->assertContains('GROUP Gulf six | 3 | $60 | 2 | $50 | 1 | $10 | 1 | $10 | 3 | 0', $lines);
        $this->assertContains('ALL | 7 | $125 | 4 | $80 | 3 | $45 | 1 | $10 | 6 | 1', $lines);
        $this->assertStringContainsString('1 fully refunded payments are left out', $text);
        $this->assertStringNotContainsString('$999', $text);

        // The path to a first payment: accounts, used, paid, and how soon.
        $this->assertContains('SA | 1 | 1 | 100.0% | 1 | 100.0% | 0.0 | 100.0% | 100.0% | 100.0% | 100.0%', $lines);
        $this->assertContains('DZ | 1 | 0 | 0.0% | 0 | 0.0% | - | - | - | - | -', $lines);

        // Who came from Google Ads follows the source record, not the click id kept at checkout.
        $this->assertContains('FROM GOOGLE ADS, Gulf six | 1 | 1 | 100.0% | 1 | 100.0% | 0.0 | 100.0% | 100.0% | 100.0% | 100.0%', $lines);
        $this->assertContains('NOT FROM GOOGLE ADS, Gulf six | 1 | 0 | 0.0% | 1 | 100.0% | 3.0 | 0.0% | 100.0% | 100.0% | 100.0%', $lines);
        $this->assertContains('FROM GOOGLE ADS, Egypt | 1 | 0 | 0.0% | 1 | 100.0% | 6.0 | 0.0% | 0.0% | 100.0% | 100.0%', $lines);
        $this->assertContains('FROM GOOGLE ADS, ALL | 3 | 1 | 33.3% | 2 | 66.7% | 3.0 | 50.0% | 50.0% | 100.0% | 100.0%', $lines);
        $this->assertContains('Google Ads campaign 111 | 1 | 1 | 100.0% | 1 | 100.0% | 0.0 | 100.0% | 100.0% | 100.0% | 100.0%', $lines);
        $this->assertContains('Google Ads campaign 222 | 1 | 0 | 0.0% | 0 | 0.0% | - | - | - | - | -', $lines);
        $this->assertStringContainsString('The accounts made since 21 Nov 2026', $text);

        // New accounts in the last 30 days before the last day, and the day-by-day table (Cairo days).
        $this->assertStringContainsString('Total 22 Nov - 21 Dec 2026: 5 new accounts. Of them: 3 came from Google Ads', $text);
        $this->assertContains('2026-12-05 | 2 | 1 | 1 | 1 | $20 | $20 | 0 | 0 | 0 | 0 | $0 | $0', $lines);
        // 23:30 UTC on the 16th is already the 17th in Cairo.
        $this->assertContains('2026-12-17 | 0 | 0 | 0 | 0 | $0 | $0 | 1 | 0 | 0 | 0 | $0 | $0', $lines);

        $this->assertStringContainsString('Every payment\'s currency had a rate.', $text);
    }

    public function test_a_currency_with_no_rate_is_named_and_never_counted_as_money(): void
    {
        $member = $this->member('other', 'FR', '2026-12-01 08:00:00');
        $this->pay($member, 'charge:1', 'card', 5000, 'XYZ', '2026-12-02 08:00:00', 'Subscription creation', 'FR');

        $lines = SalesFiguresReport::lines('2026-12-22');

        $this->assertContains('FR | 1 | $0 | 1 | $0 | 0 | $0 | 0 | $0 | 1 | 0', $lines);
        $this->assertContains('NOT CONVERTED, and so missing from the money above: XYZ 1 payments.', $lines);
    }

    public function test_without_a_source_record_the_ad_split_is_left_out_and_a_kept_click_id_still_counts(): void
    {
        $this->member('clicked', 'SA', '2026-12-05 10:00:00', 'click-z');
        $this->member('plain', 'SA', '2026-12-06 10:00:00');

        $lines = SalesFiguresReport::lines('2026-12-22');
        $text = implode("\n", $lines);

        $this->assertContains('The site has no source record yet, so these accounts cannot be told apart by where they came from.', $lines);
        $this->assertStringContainsString('2 new accounts. Of them: 1 came from Google Ads', $text);
        $this->assertStringNotContainsString('FROM GOOGLE ADS,', $text);
    }

    public function test_a_record_that_says_nothing_was_kept_gives_way_to_a_click_id_kept_at_checkout(): void
    {
        // Nothing could be kept when they joined, but checkout kept their Google click: an ad's member, and its sale.
        $kept = $this->member('kept', 'SA', '2026-12-05 10:00:00', 'click-s');
        // Nothing kept at all: still not an ad's.
        $none = $this->member('none', 'SA', '2026-12-06 10:00:00');
        // A record that names a source is never overridden by a click kept later.
        $searcher = $this->member('searcher', 'KW', '2026-12-06 10:00:00', 'click-later');
        $this->cameFrom($kept, 'unknown');
        $this->cameFrom($none, 'unknown');
        $this->cameFrom($searcher, 'search');
        $this->pay($kept, 'charge:k', 'card', 7500, 'SAR', '2026-12-05 11:00:00', 'Subscription creation', 'SA');
        $this->pay($searcher, 'charge:s', 'card', 9210, 'KWD', '2026-12-06 11:00:00', 'Subscription creation', 'KW');

        $lines = SalesFiguresReport::lines('2026-12-22');
        $text = implode("\n", $lines);

        $this->assertStringContainsString('3 new accounts. Of them: 1 came from Google Ads', $text);
        // One account from an ad, and it paid; two not from an ad, one of which paid.
        $this->assertCount(1, array_filter($lines, fn (string $line): bool => str_starts_with($line, 'FROM GOOGLE ADS, Gulf six | 1 | 0 | 0.0% | 1 | 100.0%')));
        $this->assertCount(1, array_filter($lines, fn (string $line): bool => str_starts_with($line, 'NOT FROM GOOGLE ADS, Gulf six | 2 | 0 | 0.0% | 1 | 50.0%')));
        $this->assertStringContainsString('or whose record says nothing could be kept, counts only where a Google click id was kept on it', $text);
    }

    public function test_no_name_email_or_click_id_is_in_the_figures(): void
    {
        $this->seedSales();

        $text = implode("\n", SalesFiguresReport::lines('2026-12-22'));

        foreach ($this->members as $member) {
            $this->assertStringNotContainsString((string) $member->email, $text);
            $this->assertStringNotContainsString((string) $member->name, $text);
        }
        $this->assertStringNotContainsString('click-k', $text);
        $this->assertStringNotContainsString('click-b', $text);
        $this->assertStringNotContainsString('members.test', $text);
    }

    public function test_the_page_shows_the_figures_to_an_admin_and_follows_the_chosen_day(): void
    {
        $this->seedSales();

        Livewire::actingAs($this->admin)->test(SalesFigures::class)
            ->assertSet('to', '2026-12-22')
            ->assertSee('Sign-up and sales figures, to 22 Dec 2026')
            ->assertSee('GROUP Gulf six | 3 | $60 | 2 | $50')
            ->set('to', '2026-12-07')
            ->assertSee('Sign-up and sales figures, to 7 Dec 2026')
            ->set('to', '2031-01-01')
            ->assertSet('to', '2026-12-22')
            ->set('to', 'not a day')
            ->assertSet('to', '2026-12-22');
    }

    public function test_the_figures_can_be_downloaded_as_text(): void
    {
        $this->seedSales();

        Livewire::actingAs($this->admin)->test(SalesFigures::class)
            ->callAction('download')
            ->assertFileDownloaded('listen-sales-figures-to-2026-12-22.txt');
    }

    public function test_only_admins_can_open_the_page(): void
    {
        $member = User::factory()->create();

        $this->actingAs($this->admin)->get(SalesFigures::getUrl())->assertOk()->assertSee('Sign-up and sales figures');
        $this->actingAs($member)->get(SalesFigures::getUrl())->assertForbidden();
    }
}

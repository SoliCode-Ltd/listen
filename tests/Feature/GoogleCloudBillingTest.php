<?php

namespace Tests\Feature;

use App\Filament\Resources\ExpenseResource\Pages\ListExpenses;
use App\Models\Expense;
use App\Models\SiteSetting;
use App\Models\User;
use App\Support\Billing\GoogleCloudBilling;
use App\Support\Billing\MonthlyProfit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/**
 * Billing → Spending → "Google Cloud bill": the site keeps a key that may only read
 * Google Cloud's billing table and looks at what the table holds, by invoice month
 * (App\Support\Billing\GoogleCloudBilling). It is a look only: whatever the table
 * says, nothing is written to Spending and no month's profit changes, because a
 * table Google is still filling would give a wrong bill.
 */
class GoogleCloudBillingTest extends TestCase
{
    use RefreshDatabase;

    private const TABLE = 'sample-project-123456.billing_export.gcp_billing_export_v1_0AAAAA_1BBBBB_2CCCCC';

    private User $admin;

    private string $privateKey;

    private string $publicKey;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Carbon::setTestNow('2026-12-09 10:00:00');
        $this->admin = User::factory()->create(['is_admin' => true]);
        $pair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($pair, $private);
        $this->privateKey = $private;
        $this->publicKey = openssl_pkey_get_details($pair)['key'];
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** A key file as Google Cloud downloads it. */
    private function keyFile(array $change = []): string
    {
        return json_encode(array_filter($change + [
            'type' => 'service_account',
            'project_id' => 'sample-project-123456',
            'private_key_id' => 'abc123',
            'private_key' => $this->privateKey,
            'client_email' => 'billing-reader@sample-project-123456.iam.gserviceaccount.com',
            'client_id' => '1234567890',
            'token_uri' => 'https://oauth2.googleapis.com/token',
        ], fn ($value): bool => $value !== null));
    }

    /**
     * The table as it stood on 9 December 2026, the day the export was turned on: Google had
     * written October's invoice lines in full, but only cents of what was used (its own page
     * says $42.74), and nothing of November's invoice yet.
     *
     * @return list<array{0: string, 1: string, 2: string, 3: bool, 4: int, 5: int, 6: int}>
     */
    private function tableOnTheFirstDay(): array
    {
        return [
            ['202610', 'adjustment', 'Invoice', true, -37_440_000, 0, 1],
            ['202610', 'regular', 'Gemini API', false, 500_188, -203_188, 84],
            ['202610', 'rounding_error', 'Invoice', true, 1_550, 0, 1],
            ['202610', 'tax', 'Invoice', false, 5_979_783, 0, 5],
            ['202610', 'tax', 'Invoice', true, -5_239_783, 0, 2],
            ['202611', 'regular', 'Cloud Logging', false, 0, 0, 4],
            ['202611', 'regular', 'Gemini API', false, 834_935, -332_921, 107],
        ];
    }

    /** Google's answer to the query, in its own shape: every value as text inside f and v. */
    private function answer(array $lines, array $more = []): array
    {
        $names = ['invoice_month', 'cost_type', 'currency', 'service', 'no_project', 'cost', 'credits', 'first_use', 'last_use', 'last_filled', 'row_count'];

        return $more + [
            'kind' => 'bigquery#queryResponse',
            'jobComplete' => true,
            'jobReference' => ['projectId' => 'sample-project-123456', 'jobId' => 'job_1', 'location' => 'US'],
            'schema' => ['fields' => array_map(fn (string $name): array => ['name' => $name, 'type' => 'STRING'], $names)],
            'totalRows' => (string) count($lines),
            'rows' => array_map(fn (array $line): array => ['f' => array_map(fn ($value): array => ['v' => $value], [
                $line[0], $line[1], 'USD', $line[2], $line[3] ? 'true' : 'false', (string) $line[4], (string) $line[5],
                '2026-10-01T07:00:00Z', substr($line[0], 4) === '10' ? '2026-11-01T07:00:00Z' : '2026-11-01T21:00:00Z', '2026-11-01T23:30:59Z', (string) $line[6],
            ])], $lines),
        ];
    }

    private function google(array $lines): void
    {
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'pass-1', 'token_type' => 'Bearer', 'expires_in' => 3600]),
            'bigquery.googleapis.com/*' => Http::response($this->answer($lines)),
        ]);
    }

    public function test_the_key_is_kept_encrypted_and_only_a_real_key_file_and_table_name_are_taken(): void
    {
        foreach ([
            ['not json at all', self::TABLE, 'not a service account'],
            [json_encode(['type' => 'authorized_user', 'client_id' => 'x']), self::TABLE, 'not a service account'],
            [$this->keyFile(['client_email' => null]), self::TABLE, 'missing its "client_email"'],
            [$this->keyFile(['private_key' => 'not a key']), self::TABLE, 'cannot be read'],
            [$this->keyFile(), 'billing_export.table', 'three parts with dots'],
            [$this->keyFile(), self::TABLE.'` WHERE 1=1; --', 'three parts with dots'],
            ['', self::TABLE, 'Choose the key file'],
        ] as [$key, $table, $why]) {
            try {
                GoogleCloudBilling::keep($key, $table);
                $this->fail('taken: '.$why);
            } catch (InvalidArgumentException $refused) {
                $this->assertStringContainsString($why, $refused->getMessage());
            }
        }
        $this->assertFalse(GoogleCloudBilling::connected());
        $this->assertSame(0, SiteSetting::query()->whereIn('key', [GoogleCloudBilling::KEY_SETTING, GoogleCloudBilling::TABLE_SETTING])->count());

        GoogleCloudBilling::keep($this->keyFile(), '`'.self::TABLE.'`');
        $this->assertTrue(GoogleCloudBilling::connected());
        $this->assertSame(self::TABLE, GoogleCloudBilling::table());
        $this->assertSame('billing-reader@sample-project-123456.iam.gserviceaccount.com', GoogleCloudBilling::account());
        $kept = (string) SiteSetting::query()->where('key', GoogleCloudBilling::KEY_SETTING)->value('value');
        $this->assertStringNotContainsString('PRIVATE KEY', $kept);
        $this->assertStringNotContainsString('billing-reader', $kept);

        // The table's name can be changed without choosing the key again.
        GoogleCloudBilling::keep(null, 'sample-project-123456.billing_export.another_table');
        $this->assertSame('sample-project-123456.billing_export.another_table', GoogleCloudBilling::table());
        $this->assertSame('billing-reader@sample-project-123456.iam.gserviceaccount.com', GoogleCloudBilling::account());

        GoogleCloudBilling::forget();
        $this->assertNull(GoogleCloudBilling::account());
        $this->assertFalse(GoogleCloudBilling::connected());
    }

    public function test_a_look_reads_the_table_by_invoice_month_and_writes_no_bill(): void
    {
        GoogleCloudBilling::keep($this->keyFile(), self::TABLE);
        $this->google($this->tableOnTheFirstDay());

        $found = app(GoogleCloudBilling::class)->look();

        // Google is asked as its documentation says: a note signed by the key, good for ten minutes, for reading only.
        Http::assertSent(function (Request $request): bool {
            if ($request->url() !== 'https://oauth2.googleapis.com/token') {
                return false;
            }
            $this->assertSame('urn:ietf:params:oauth:grant-type:jwt-bearer', $request['grant_type']);
            [$header, $claims, $signature] = explode('.', $request['assertion']);
            $decode = fn (string $part): string => base64_decode(strtr($part, '-_', '+/'));
            $this->assertSame(['alg' => 'RS256', 'typ' => 'JWT'], json_decode($decode($header), true));
            $this->assertSame([
                'iss' => 'billing-reader@sample-project-123456.iam.gserviceaccount.com',
                'scope' => 'https://www.googleapis.com/auth/bigquery.readonly',
                'aud' => 'https://oauth2.googleapis.com/token',
                'iat' => Carbon::now()->getTimestamp(),
                'exp' => Carbon::now()->getTimestamp() + 600,
            ], json_decode($decode($claims), true));
            $this->assertSame(1, openssl_verify($header.'.'.$claims, $decode($signature), $this->publicKey, OPENSSL_ALGO_SHA256));

            return true;
        });
        Http::assertSent(function (Request $request): bool {
            if (! str_starts_with($request->url(), 'https://bigquery.googleapis.com/')) {
                return false;
            }
            $this->assertSame('https://bigquery.googleapis.com/bigquery/v2/projects/sample-project-123456/queries', $request->url());
            $this->assertSame('POST', $request->method());
            $this->assertSame(['Bearer pass-1'], $request->header('Authorization'));
            $this->assertFalse($request['useLegacySql']);
            $this->assertStringStartsWith('SELECT ', $request['query']);
            $this->assertStringContainsString('FROM `'.self::TABLE.'` GROUP BY', $request['query']);
            $this->assertStringContainsString('UNNEST(credits)', $request['query']);
            // A look: nothing that writes, and one statement.
            $this->assertDoesNotMatchRegularExpression('/\b(INSERT|UPDATE|DELETE|MERGE|CREATE|DROP|ALTER|TRUNCATE)\b|;/i', $request['query']);

            return true;
        });
        Http::assertSentCount(2);

        $this->assertSame([204, ['USD'], '2026-10-01T07:00:00Z', '2026-11-01T21:00:00Z', '2026-11-01T23:30:59Z'],
            [$found['rows'], $found['currency'], $found['first_use'], $found['last_use'], $found['last_filled']]);
        $this->assertSame(['2026-10', '2026-11'], array_keys($found['months']));
        $october = $found['months']['2026-10'];
        // $0.500188 used less $0.203188 of Google's savings; tax rows that come to $0.74; $37.44 moved off the invoice.
        $this->assertSame([297_000, 740_000, -37_440_000, 1_550, 93], [$october['use'], $october['tax'], $october['adjustments'], $october['rounding'], $october['rows']]);
        $this->assertSame($october['use'] + $october['tax'] + $october['adjustments'] + $october['rounding'], $october['all']);
        $this->assertSame('−$36.40', GoogleCloudBilling::amount($october['all']));
        $this->assertCount(5, $october['lines']);
        $this->assertSame([502_014, 0, 0, 0, 502_014], array_values(array_intersect_key($found['months']['2026-11'], array_flip(['use', 'tax', 'adjustments', 'rounding', 'all']))));

        // That table is not a bill: October's use is cents where Google's own page says $42.74.
        // Nothing reaches Spending, and no month has a bill.
        $this->assertSame(0, Expense::query()->count());
        $this->assertSame([], array_filter(MonthlyProfit::sheet()['months'], fn (array $month): bool => $month['providers_basis'] === 'bill'));

        // What was found is kept for the admin page, without its lines.
        $kept = GoogleCloudBilling::lastCheck();
        $this->assertSame([204, -36_401_450], [$kept['rows'], $kept['months']['2026-10']['all']]);
        $this->assertArrayNotHasKey('lines', $kept['months']['2026-10']);
        // The read-only report for the servers keeps nothing.
        SiteSetting::query()->where('key', GoogleCloudBilling::LAST_CHECK_SETTING)->delete();
        app(GoogleCloudBilling::class)->look(false);
        $this->assertNull(GoogleCloudBilling::lastCheck());
    }

    public function test_a_query_still_running_is_waited_for_and_a_refusal_is_said_in_googles_words_without_the_key(): void
    {
        GoogleCloudBilling::keep($this->keyFile(), self::TABLE);

        // Not finished at first: the result is asked for again.
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'pass-1']),
            'bigquery.googleapis.com/bigquery/v2/projects/sample-project-123456/queries/job_1*' => Http::response($this->answer($this->tableOnTheFirstDay())),
            'bigquery.googleapis.com/*' => Http::response(['jobComplete' => false, 'jobReference' => ['projectId' => 'sample-project-123456', 'jobId' => 'job_1', 'location' => 'US']]),
        ]);
        $this->assertSame(204, app(GoogleCloudBilling::class)->look(false)['rows']);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET' && str_contains($request->url(), '/queries/job_1?') && str_contains($request->url(), 'location=US'));

    }

    public function test_a_refusal_is_said_in_googles_own_words_without_the_key(): void
    {
        GoogleCloudBilling::keep($this->keyFile(), self::TABLE);

        // The key is refused.
        Http::fake(['oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant', 'error_description' => 'Invalid JWT Signature.'], 400)]);
        try {
            app(GoogleCloudBilling::class)->look();
            $this->fail('a refused key gave a result');
        } catch (RuntimeException $failed) {
            $this->assertSame('Google did not accept the key (400): Invalid JWT Signature.', $failed->getMessage());
        }

        $this->assertNull(GoogleCloudBilling::lastCheck());
    }

    public function test_an_account_that_may_not_read_the_table_is_said_and_with_nothing_kept_google_is_not_asked(): void
    {
        GoogleCloudBilling::keep($this->keyFile(), self::TABLE);
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'pass-2']),
            'bigquery.googleapis.com/*' => Http::response(['error' => ['code' => 403, 'message' => 'Access Denied: Table sample: User does not have permission to query table.']], 403),
        ]);
        try {
            app(GoogleCloudBilling::class)->look();
            $this->fail('a refused query gave a result');
        } catch (RuntimeException $failed) {
            $this->assertStringContainsString('Google did not run the query (403): Access Denied', $failed->getMessage());
            $this->assertStringNotContainsString('pass-2', $failed->getMessage());
            $this->assertStringNotContainsString('PRIVATE', $failed->getMessage());
        }
        $this->assertNull(GoogleCloudBilling::lastCheck());

        // With nothing kept, Google is not asked at all.
        GoogleCloudBilling::forget();
        $asked = Http::recorded()->count();
        try {
            app(GoogleCloudBilling::class)->look();
            $this->fail('looked without a key');
        } catch (RuntimeException $failed) {
            $this->assertStringContainsString('not both kept yet', $failed->getMessage());
        }
        $this->assertSame($asked, Http::recorded()->count());
    }

    public function test_when_google_says_no_after_saving_that_is_shown_and_the_key_stays(): void
    {
        $this->actingAs($this->admin);
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'pass-1']),
            'bigquery.googleapis.com/*' => Http::response(['error' => ['message' => 'Not found: Table sample']], 404),
        ]);
        Livewire::test(ListExpenses::class)
            ->callAction('googleCloudBill', data: ['key_file' => UploadedFile::fake()->createWithContent('key.json', $this->keyFile()), 'table' => self::TABLE])
            ->assertHasNoActionErrors()
            ->assertNotified('Saved, but the table could not be read');
        $this->assertTrue(GoogleCloudBilling::connected());
        $this->assertNull(GoogleCloudBilling::lastCheck());
    }

    public function test_the_admin_gives_the_key_file_on_the_spending_page_and_sees_what_the_table_holds(): void
    {
        $this->actingAs($this->admin);
        $this->google($this->tableOnTheFirstDay());

        Livewire::test(ListExpenses::class)
            ->mountAction('googleCloudBill')
            ->assertMountedActionModalSee('no bill is taken from it')
            ->assertMountedActionModalSee('None yet.')
            ->assertMountedActionModalSee('Nothing yet.');

        // Without a file there is nothing to save.
        Livewire::test(ListExpenses::class)
            ->callAction('googleCloudBill', data: ['table' => self::TABLE])
            ->assertHasActionErrors(['key_file']);
        $this->assertFalse(GoogleCloudBilling::connected());

        // A file that is not a key is said, and not kept.
        Livewire::test(ListExpenses::class)
            ->callAction('googleCloudBill', data: ['key_file' => UploadedFile::fake()->createWithContent('notes.json', '{"hello": "there"}'), 'table' => self::TABLE])
            ->assertNotified('Not saved');
        $this->assertFalse(GoogleCloudBilling::connected());

        Livewire::test(ListExpenses::class)
            ->callAction('googleCloudBill', data: ['key_file' => UploadedFile::fake()->createWithContent('key.json', $this->keyFile()), 'table' => self::TABLE])
            ->assertHasNoActionErrors()
            ->assertNotified('Saved. Google answered: 204 lines in the table');
        $this->assertTrue(GoogleCloudBilling::connected());
        $this->assertSame(0, Expense::query()->count());

        // Opened again: which key is kept (never the key), and each month the table holds.
        $page = Livewire::test(ListExpenses::class)
            ->mountAction('googleCloudBill')
            ->assertMountedActionModalSee('For billing-reader@sample-project-123456.iam.gserviceaccount.com')
            ->assertMountedActionModalSee('9 December 2026, 10:00 UTC: 204 lines, last filled by Google 1 November 2026, 23:30 UTC.')
            ->assertMountedActionModalSee('October 2026: used, after savings $0.30 · tax $0.74 · moved off the invoice −$37.44 · all lines −$36.40')
            ->assertMountedActionModalSee('November 2026: used, after savings $0.50')
            ->assertMountedActionModalSee('A new key file, to replace it')
            ->assertMountedActionModalDontSee('PRIVATE KEY');
        $this->assertStringNotContainsString(substr($this->privateKey, 40, 40), $page->html());

        // Looking again needs no file.
        Livewire::test(ListExpenses::class)
            ->callAction('googleCloudBill', data: ['table' => self::TABLE])
            ->assertHasNoActionErrors()
            ->assertNotified('Saved. Google answered: 204 lines in the table');

        // The key can be thrown away from the same dialog.
        Livewire::test(ListExpenses::class)
            ->callAction([['name' => 'googleCloudBill'], ['name' => 'forgetGoogleCloudKey']])
            ->assertNotified('The key was thrown away.');
        $this->assertFalse(GoogleCloudBilling::connected());

        // Anyone else never reaches the page.
        $this->actingAs(User::factory()->create());
        $this->get('/admin/spending')->assertForbidden();
    }
}

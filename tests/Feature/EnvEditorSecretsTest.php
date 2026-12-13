<?php

namespace Tests\Feature;

use App\Filament\Pages\EnvEditor;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The Environment Editor never sends a secret value to the browser (not in
 * the page, not in the Livewire snapshot), and a save never writes an empty
 * value or a placeholder over a real secret: a secret can only be replaced.
 * Every test works on a throwaway .env, never the real one.
 */
class EnvEditorSecretsTest extends TestCase
{
    use RefreshDatabase;

    /** Each secret's value carries its own marker, so any leak is caught by name. */
    private const SECRETS = [
        'APP_KEY' => 'SENTINELappkey111',
        'DB_PASSWORD' => 'SENTINELdbpass222',
        'STRIPE_KEY' => 'SENTINELpublish333',
        'REDIS_URL' => 'SENTINELredis444',
        'FCM_CREDENTIALS_JSON' => 'SENTINELjson555',
        'GOOGLE_PRIVATE_KEY' => 'SENTINELpem666',
        'SENTRY_LARAVEL_DSN' => 'SENTINELdsn777',
        'ODD_NAME_PAYMENT' => 'SENTINELlive888',
        'WHATSAPP_APP_SECRET' => 'SENTINELsecret999',
    ];

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/env-secrets-'.uniqid();
        File::makeDirectory($this->dir);
        $this->writeEnv($this->fixture());
        $this->app->useEnvironmentPath($this->dir);
        $this->app->loadEnvironmentFrom('.env');
        $this->app->useStoragePath($this->dir.'/storage');

        $this->actingAs(User::factory()->create(['is_admin' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function fixture(string $eol = "\n", bool $trailingNewline = true): string
    {
        $lines = [
            '# Listen settings, with = and "quotes" in a comment',
            'APP_NAME=Listen',
            'APP_KEY=base64:SENTINELappkey111=',
            'DB_PASSWORD=\'SENTINELdbpass222 with space\'',
            'STRIPE_SECRET=',
            'STRIPE_KEY="pk_SENTINELpublish333"',
            'REDIS_URL=redis://cache:SENTINELredis444@cache.internal:6379/0',
            'FCM_CREDENTIALS_JSON=\'{"type":"service_account","private_key":"SENTINELjson555"}\'',
            'SPEECH_TTS_CREDENTIALS_PATH=/home/listen/creds.json',
            'GOOGLE_PRIVATE_KEY="-----BEGIN KEY-----\nSENTINELpem666\n-----END KEY-----\n"',
            'SENTRY_LARAVEL_DSN=https://SENTINELdsn777@o1.ingest.example.com/1',
            'ODD_NAME_PAYMENT=sk_live_SENTINELlive888',
            'WHATSAPP_APP_SECRET="SENTINELsecret999"',
            '',
            'LISTEN_BILLING_GRACE_DAYS=7',
            'MAIL_FROM_NAME="Listen Studio"',
            'SITE_MOTTO="We are #1"',
            'APP_URL=https://listen.example.com',
        ];

        return implode($eol, $lines).($trailingNewline ? $eol : '');
    }

    public function test_no_secret_value_reaches_the_page_or_the_livewire_snapshot(): void
    {
        $html = $this->get(EnvEditor::getUrl())->assertOk()->getContent();
        $this->assertNoSecretIn($html, 'the page as served (with its wire:snapshot)');
        $this->assertStringContainsString('Set (hidden)', $html);
        $this->assertStringContainsString('Not set', $html, 'an empty secret says so');

        $page = Livewire::test(EnvEditor::class);
        $this->assertNoSecretIn($page->html(), 'the component HTML');
        $this->assertNoSecretIn(json_encode($page->snapshot), 'the Livewire snapshot');

        $shown = collect($page->get('data.entries'))->pluck('value', 'key');
        foreach (array_keys(self::SECRETS) as $key) {
            $this->assertSame('', $shown[$key], $key.' starts empty');
        }
        // Settings that are not secret show as today.
        $this->assertSame('7', $shown['LISTEN_BILLING_GRACE_DAYS']);
        $this->assertSame('Listen Studio', $shown['MAIL_FROM_NAME']);
        $this->assertSame('We are #1', $shown['SITE_MOTTO']);
        $this->assertSame('/home/listen/creds.json', $shown['SPEECH_TTS_CREDENTIALS_PATH'], 'a file location is not a secret');
        $this->assertSame('https://listen.example.com', $shown['APP_URL'], 'a web address without a password is shown');
        $this->assertSame(['STRIPE_SECRET' => false], array_filter($page->get('hiddenKeys'), fn (bool $set): bool => ! $set));
    }

    public function test_no_secret_value_comes_back_after_a_save_or_a_refused_save(): void
    {
        $page = Livewire::test(EnvEditor::class);
        $page->set('data.entries', $this->withValue($page->get('data.entries'), 'DB_PASSWORD', 'NEWSENTINELdb'))
            ->call('save')
            ->assertNotified('.env file updated successfully');
        $this->assertNoSecretIn(json_encode($page->snapshot).json_encode($page->effects), 'the response after a save');
        $this->assertStringNotContainsString('NEWSENTINELdb', json_encode($page->snapshot).json_encode($page->effects), 'the new value is gone once saved');

        $entries = $page->get('data.entries');
        $entries['dup'] = ['key' => 'APP_NAME', 'value' => 'Other', 'is_new' => true];
        $page->set('data.entries', $entries)->call('save')->assertNotified('APP_NAME is listed twice');
        $this->assertNoSecretIn(json_encode($page->snapshot).json_encode($page->effects), 'the response after a refused save');
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function fileShapes(): array
    {
        return [
            'Unix line ends' => ["\n", true],
            'Windows line ends' => ["\r\n", true],
            'no newline at the end' => ["\n", false],
        ];
    }

    #[DataProvider('fileShapes')]
    public function test_saving_with_no_change_leaves_the_file_byte_identical(string $eol, bool $trailingNewline): void
    {
        $this->writeEnv($this->fixture($eol, $trailingNewline));
        $before = $this->env();

        Livewire::test(EnvEditor::class)->call('save')->assertHasNoErrors()->assertNotified('.env file updated successfully');

        $this->assertSame($before, $this->env());
        $this->assertSame([], glob($this->dir.'/storage/app/listen-deploy/env.backup-*') ?: [], 'nothing was written');
    }

    public function test_a_secret_left_empty_or_blank_is_kept_exactly(): void
    {
        $before = $this->env();
        $page = Livewire::test(EnvEditor::class);
        $entries = $page->get('data.entries');
        $entries = $this->withValue($entries, 'APP_KEY', '   ');
        $entries = $this->withValue($entries, 'DB_PASSWORD', null);
        $entries = $this->withValue($entries, 'STRIPE_SECRET', '');

        $page->set('data.entries', $entries)->call('save')->assertNotified('.env file updated successfully');

        $this->assertSame($before, $this->env());
    }

    #[DataProvider('fileShapes')]
    public function test_replacing_one_secret_changes_only_its_line(string $eol, bool $trailingNewline): void
    {
        $this->writeEnv($this->fixture($eol, $trailingNewline));
        $before = $this->env();

        $page = Livewire::test(EnvEditor::class);
        $page->set('data.entries', $this->withValue($page->get('data.entries'), 'DB_PASSWORD', 'brand new pass'))
            ->call('save')
            ->assertNotified('.env file updated successfully');

        $this->assertOnlyLineChanged($before, $this->env(), 'DB_PASSWORD', 'DB_PASSWORD="brand new pass"');
    }

    public function test_a_secret_found_by_its_value_is_hidden_and_can_be_replaced(): void
    {
        $before = $this->env();
        $page = Livewire::test(EnvEditor::class);
        $page->set('data.entries', $this->withValue($page->get('data.entries'), 'REDIS_URL', 'redis://cache:other@cache.internal:6379/0'))
            ->call('save');

        $this->assertOnlyLineChanged($before, $this->env(), 'REDIS_URL', 'REDIS_URL=redis://cache:other@cache.internal:6379/0');
    }

    public function test_a_setting_that_is_not_secret_is_edited_as_today(): void
    {
        $before = $this->env();
        $page = Livewire::test(EnvEditor::class);
        $page->set('data.entries', $this->withValue($page->get('data.entries'), 'LISTEN_BILLING_GRACE_DAYS', '10'))
            ->call('save');

        $this->assertOnlyLineChanged($before, $this->env(), 'LISTEN_BILLING_GRACE_DAYS', 'LISTEN_BILLING_GRACE_DAYS=10');
    }

    public function test_the_page_cannot_be_told_a_secret_is_not_hidden(): void
    {
        $page = Livewire::test(EnvEditor::class);

        $this->expectException(CannotUpdateLockedPropertyException::class);
        $page->set('hiddenKeys', []);
    }

    public function test_a_secret_is_still_kept_when_the_form_claims_it_is_a_new_row(): void
    {
        $before = $this->env();
        $page = Livewire::test(EnvEditor::class);
        $entries = $page->get('data.entries');
        foreach ($entries as $id => $entry) {
            if ($entry['key'] === 'WHATSAPP_APP_SECRET') {
                $entries[$id]['is_new'] = true;
            }
        }

        $page->set('data.entries', $entries)->call('save');

        $this->assertSame($before, $this->env());
    }

    public function test_a_secret_written_over_several_lines_is_kept_and_cannot_be_half_replaced(): void
    {
        $this->writeEnv("APP_NAME=Listen\nAPNS_PRIVATE_KEY=\"-----BEGIN KEY-----\nSENTINELmulti\n-----END KEY-----\"\nLISTEN_BILLING_GRACE_DAYS=7\n");
        $before = $this->env();

        $page = Livewire::test(EnvEditor::class);
        $this->assertStringNotContainsString('SENTINELmulti', json_encode($page->snapshot).$page->html());
        $page->call('save');
        $this->assertSame($before, $this->env(), 'a save with no change leaves it alone');

        $page = Livewire::test(EnvEditor::class);
        $page->set('data.entries', $this->withValue($page->get('data.entries'), 'APNS_PRIVATE_KEY', 'new'))
            ->call('save')
            ->assertNotified('APNS_PRIVATE_KEY runs over several lines in .env');
        $this->assertSame($before, $this->env());
    }

    private function assertNoSecretIn(string $text, string $where): void
    {
        foreach (self::SECRETS as $key => $marker) {
            $this->assertStringNotContainsString($marker, $text, "{$key}'s value is in {$where}");
        }
    }

    private function assertOnlyLineChanged(string $before, string $after, string $key, string $newLine): void
    {
        $old = preg_split('/(?<=\n)/', $before);
        $new = preg_split('/(?<=\n)/', $after);
        $this->assertCount(count($old), $new, 'no line added or removed');
        foreach ($old as $i => $line) {
            if (str_starts_with($line, $key.'=')) {
                $ending = substr($line, strlen(rtrim($line, "\r\n")));
                $this->assertSame($newLine.$ending, $new[$i], 'the new line keeps the line\'s own ending');
            } else {
                $this->assertSame($line, $new[$i], 'line '.($i + 1).' is untouched');
            }
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $entries
     * @return array<string, array<string, mixed>>
     */
    private function withValue(array $entries, string $key, ?string $value): array
    {
        foreach ($entries as $id => $entry) {
            if ($entry['key'] === $key) {
                $entries[$id]['value'] = $value;
            }
        }

        return $entries;
    }

    private function writeEnv(string $content): void
    {
        File::put($this->dir.'/.env', $content);
    }

    private function env(): string
    {
        return File::get($this->dir.'/.env');
    }
}

<?php

namespace App\Filament\Pages;

use App\Support\EnvFile;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Locked;
use RuntimeException;
use Throwable;

class EnvEditor extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-document-magnifying-glass';

    protected static string|\UnitEnum|null $navigationGroup = 'System';

    protected static ?int $navigationSort = 3;

    protected static ?string $title = 'Environment Editor';

    protected string $view = 'filament.pages.env-editor';

    public ?array $data = [];

    /**
     * Values as loaded, so saving only rewrites the lines that changed.
     * Settings that are not secret only: a secret's value never leaves the server.
     */
    #[Locked]
    public array $originalValues = [];

    /**
     * Keys whose value runs over several lines, which a one-line field cannot
     * show: those are shown, and saved, as written in .env (with \n and the like).
     */
    #[Locked]
    public array $rawKeys = [];

    /**
     * Secret keys as loaded, name => whether it has a value. Names only: the
     * page shows "set (hidden)" or "not set" and the field starts empty, so a
     * secret can be replaced but never read back.
     *
     * @var array<string, bool>
     */
    #[Locked]
    public array $hiddenKeys = [];

    /** A name with any of these anywhere in it is a secret. */
    protected const SECRET_WORDS = ['SECRET', 'PASSWORD', 'PASSWD', 'PASSPHRASE', 'CREDENTIAL', 'PRIVATE', 'SALT', 'HASH', 'WEBHOOK_URL'];

    /**
     * Names that would read as secrets but hold settings anyone may see: a file
     * location, a public address, counts of tokens, and the framework's own names.
     * Their value is still hidden when it is a secret itself (see isSecret).
     */
    protected const NOT_SECRET_NAMES = ['/_PATH$/', '/_TOKEN_URI$/', '/_PER_TOKEN$/', '/^DB_FOREIGN_KEYS$/', '/^AUTH_PASSWORD_(BROKER|TIMEOUT|RESET_TOKEN_TABLE)$/'];

    public function mount(): void
    {
        // Only admins can access the env editor
        if (! auth()->user()?->is_admin) {
            abort(403, 'Only admins can access the environment editor.');
        }

        $this->loadEntries();
    }

    protected function loadEntries(): void
    {
        $this->originalValues = [];
        $this->rawKeys = [];
        $this->hiddenKeys = [];
        $rows = [];

        $envPath = $this->envPath();
        foreach ($this->parseEnv(File::exists($envPath) ? File::get($envPath) : '') as $entry) {
            $key = $entry['key'];
            $value = $entry['value'];
            if ($entry['raw']) {
                $this->rawKeys[$key] = true;
            }

            if ($entry['spans'] || $this->isSecret($key, $value)) {
                // Never sent to the browser: the field starts empty and only takes a new value.
                $this->hiddenKeys[$key] = trim($value) !== '';
                $value = '';
            } else {
                $this->originalValues[$key] = $value;
            }

            $rows[] = ['key' => $key, 'value' => $value, 'is_new' => false];
        }

        $this->form->fill(['entries' => $rows]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Environment Variables')
                    ->description('Edit .env values, or add a new one with "Add variable" at the bottom. Secret values (keys, passwords, tokens, private keys) are never shown: they read "set (hidden)" or "not set", and typing in one replaces it, while leaving it empty keeps it as it is. Existing variables cannot be renamed or removed here.')
                    ->schema([
                        Repeater::make('entries')
                            ->schema([
                                Hidden::make('is_new')
                                    ->default(true),
                                TextInput::make('key')
                                    ->label('Key')
                                    ->placeholder('NEW_SETTING_NAME')
                                    ->required()
                                    ->maxLength(100)
                                    ->regex('/^[A-Z][A-Z0-9_]*$/')
                                    ->validationMessages(['regex' => 'Use capital letters, digits and underscores, starting with a letter (e.g. LISTEN_STRIPE_TRIAL_ACTIONS).'])
                                    ->disabled(fn (Get $get): bool => ! $get('is_new'))
                                    ->dehydrated(),
                                TextInput::make('value')
                                    ->label('Value')
                                    // A plain field, never a password one: an empty password field invites the
                                    // browser to fill in the admin's own password, which a save would then write.
                                    ->autocomplete('off')
                                    ->placeholder(fn (Get $get): ?string => $this->isHiddenRow($get('key'), $get('is_new'))
                                        ? ($this->hiddenKeys[$get('key')] ? 'Set (hidden). Type a new value to replace it' : 'Not set. Type a value to set it')
                                            .(isset($this->rawKeys[$get('key')]) ? ', with \\n for each line break' : '')
                                        : null)
                                    ->extraInputAttributes(fn (Get $get): array => $this->isHiddenRow($get('key'), $get('is_new'))
                                        ? ['spellcheck' => 'false', 'data-1p-ignore' => 'true', 'data-lpignore' => 'true', 'data-bwignore' => 'true']
                                        : []),
                            ])
                            ->columns(2)
                            ->addable()
                            ->addActionLabel('Add variable')
                            // Only rows added on this page (not saved yet) can be removed.
                            ->deletable()
                            ->deleteAction(fn (Action $action) => $action->visible(
                                fn (array $arguments, Repeater $component): bool => (bool) ($component->getState()[$arguments['item']]['is_new'] ?? false)
                            ))
                            ->reorderable(false),
                    ]),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        if (! auth()->user()?->is_admin) {
            Notification::make()
                ->title('Only admins can edit environment variables')
                ->danger()
                ->send();

            return;
        }

        $data = $this->form->getState();
        $entries = $data['entries'] ?? [];

        $envPath = $this->envPath();
        $envContent = File::exists($envPath) ? File::get($envPath) : '';
        $before = $envContent;
        $changed = [];

        // The file as it is now, so a secret is recognised from the server's copy, never from the form.
        $onDisk = [];
        foreach ($this->parseEnv($envContent) as $diskEntry) {
            $onDisk[$diskEntry['key']] = $diskEntry;
        }

        $seen = [];
        foreach ($entries as $entry) {
            $key = trim((string) ($entry['key'] ?? ''));
            if (! preg_match('/^[A-Z][A-Z0-9_]*$/', $key)) {
                continue;
            }

            if (isset($seen[$key])) {
                Notification::make()
                    ->title("{$key} is listed twice")
                    ->body('Nothing was saved. Remove the duplicate and save again.')
                    ->danger()
                    ->send();

                return;
            }
            $seen[$key] = true;

            $value = (string) ($entry['value'] ?? '');
            if (array_key_exists($key, $this->originalValues) && $this->originalValues[$key] === $value) {
                continue; // unchanged: leave the line exactly as it is
            }

            $current = $onDisk[$key] ?? null;
            $secret = array_key_exists($key, $this->hiddenKeys)
                || ($current !== null && ($current['spans'] || $this->isSecret($key, $current['value'])));
            if ($secret && trim($value) === '') {
                continue; // a hidden secret left empty is kept exactly as it is
            }
            if ($current !== null && $current['value'] === $value) {
                continue; // typed the value it already has
            }

            if ($current !== null && $current['spans']) {
                // Only its first line would be replaced, leaving the rest behind.
                Notification::make()
                    ->title("{$key} runs over several lines in .env")
                    ->body('Nothing was saved. Change it on the server, or leave it empty here.')
                    ->danger()
                    ->persistent()
                    ->send();

                return;
            }

            $raw = $current !== null ? $current['raw'] : isset($this->rawKeys[$key]);
            $line = $key.'='.($raw ? $this->writtenValue($value) : $this->escapeValue($value));
            $changed[] = $key;

            // Replace the line in .env, or add it at the end if it is new.
            $pattern = '/^'.preg_quote($key, '/').'=[^\r\n]*/m'; // the line's own ending (\r\n too) stays
            if (preg_match($pattern, $envContent)) {
                $envContent = preg_replace_callback($pattern, fn () => $line, $envContent);
            } else {
                $envContent = rtrim($envContent, "\n")."\n".$line."\n";
            }
        }

        $backupNote = '';
        if ($envContent !== $before) {
            try {
                $backup = EnvFile::write($envPath, $envContent);
            } catch (RuntimeException $e) {
                Notification::make()
                    ->title('Nothing was saved')
                    ->body($e->getMessage())
                    ->danger()
                    ->persistent()
                    ->send();

                return;
            }

            // Names only: the values are secrets.
            Log::info('Env editor saved .env.', [
                'admin_id' => auth()->id(),
                'keys' => $changed,
                'backup' => $backup !== null ? basename($backup) : null,
            ]);
            $backupNote = $backup !== null
                ? ' The previous file was kept as storage/app/listen-deploy/'.basename($backup).'.'
                : ' No copy of the previous file could be kept.';
        }

        $cacheNote = $this->refreshConfigCache();

        $this->loadEntries();

        Notification::make()
            ->title('.env file updated successfully')
            ->body($cacheNote.$backupNote)
            ->success()
            ->send();
    }

    /**
     * The app reads most settings from the cached config, so a saved .env
     * only takes effect once that cache is rebuilt.
     */
    protected function refreshConfigCache(): string
    {
        try {
            if (app()->configurationIsCached()) {
                Artisan::call('config:cache');

                return 'Settings cache rebuilt: the new values are in use now.';
            }

            return 'The new values are in use from the next request.';
        } catch (Throwable $e) {
            Log::error('Env editor could not rebuild the config cache.', ['error' => $e->getMessage()]);

            return 'Saved, but the settings cache could not be rebuilt. Run "php artisan config:cache" on the server.';
        }
    }

    protected function escapeValue(string $value): string
    {
        return EnvFile::value($value);
    }

    /**
     * A value edited as written in .env (see $rawKeys): its \n and the like
     * stay escapes, and only a quote that is not escaped yet gets escaped.
     */
    protected function writtenValue(string $value): string
    {
        $value = str_replace(["\r", "\n"], '', $value);

        return '"'.preg_replace('/(?<!\\\\)"/', '\\"', $value).'"';
    }

    protected function envPath(): string
    {
        return app()->environmentFilePath();
    }

    /**
     * Each KEY=value line of $content: the value as the app reads it, or as
     * written when it runs over several lines (raw); spans when the line
     * cannot be read alone because its value goes on to the next lines.
     *
     * @return list<array{key: string, value: string, raw: bool, spans: bool}>
     */
    protected function parseEnv(string $content): array
    {
        $entries = [];
        $lines = explode("\n", $content);

        for ($i = 0, $count = count($lines); $i < $count; $i++) {
            $line = trim($lines[$i]);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if (str_contains($line, '=')) {
                [$key, $value] = explode('=', $line, 2);
                $key = trim($key);

                // Shown as the app reads it, so saving it back changes nothing.
                $read = EnvFile::read($line);
                $raw = false;
                if ($read !== null && ! preg_match('/[\r\n]/', $read)) {
                    $value = $read;
                } else {
                    $value = trim($value, " \t\n\r\0\x0B\"'");
                    $raw = true;
                }

                if ($read === null) {
                    // Its value goes on over the next lines (a private key, a JSON file):
                    // those lines are part of it, never variables of their own.
                    $text = rtrim($lines[$i], "\r");
                    while ($i + 1 < $count) {
                        $text .= "\n".rtrim($lines[++$i], "\r");
                        if (EnvFile::read($text) !== null) {
                            break;
                        }
                    }
                }

                $entries[] = ['key' => $key, 'value' => $value, 'raw' => $raw, 'spans' => $read === null];
            }
        }

        return $entries;
    }

    /**
     * A secret, never sent to the browser: by its name (an API key, token,
     * password, private key, credentials, signing salt, webhook address), or
     * by its value whatever its name: a web address with anything before its
     * host (user:password@, token@) or a key, token or signature in its query,
     * a private key, a service account's JSON or a payment key.
     */
    protected function isSecret(string $key, string $value): bool
    {
        $value = trim($value);
        if (preg_match('~^[a-z][a-z0-9+.\-]*://[^\s/?#]*@~i', $value) // anything before the host: user:pass@, token@
            || preg_match('~^[a-z][a-z0-9+.\-]*://[^\s/?#@:]+:[^\s?#]*@~i', $value) // a password with a / in it
            || (str_contains($value, '://') && preg_match('~[?&][\w.\-]*(key|token|secret|sig|password|passwd|pass|pwd|credential)[\w.\-]*=~i', $value))
            || str_contains($value, '-----BEGIN')
            || str_contains($value, 'private_key')
            || preg_match('/^(sk|rk)_(live|test)_|^whsec_/', $value)) {
            return true;
        }

        $name = strtoupper($key);
        foreach (self::NOT_SECRET_NAMES as $pattern) {
            if (preg_match($pattern, $name)) {
                return false;
            }
        }

        foreach (self::SECRET_WORDS as $word) {
            if (str_contains($name, $word)) {
                return true;
            }
        }

        // Shorter words count as a whole part of the name, so MAX_TOKENS or
        // GOOGLE_OAUTH_VERIFY_SSL stay plain settings: KEY and TOKEN (also as
        // in APIKEY), KEYS, PASS, PWD, DSN, JSON, and AUTH as the last part.
        $parts = explode('_', $name);
        foreach ($parts as $part) {
            if (str_ends_with($part, 'KEY') || str_ends_with($part, 'TOKEN') || in_array($part, ['KEYS', 'PASS', 'PWD', 'DSN', 'JSON'], true)) {
                return true;
            }
        }

        return in_array(end($parts), ['AUTH', 'WEBHOOK'], true);
    }

    /** A row loaded from .env whose value is hidden. */
    protected function isHiddenRow(mixed $key, mixed $isNew): bool
    {
        return ! $isNew && is_string($key) && array_key_exists($key, $this->hiddenKeys);
    }
}

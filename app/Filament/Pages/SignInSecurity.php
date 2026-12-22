<?php

namespace App\Filament\Pages;

use App\Models\User;
use App\Support\Admin\AdminAuthenticator;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Livewire\Attributes\Locked;

/**
 * The admin's authenticator app (App\Support\Admin\AdminAuthenticator): whether it is on,
 * how many recovery codes are left, the wrong codes typed (in a row, in all, and the last
 * one's time, so the admin sees someone guessing), and new recovery codes (the current code
 * from the app first). There is no way to turn it off here: losing the phone and the recovery codes
 * takes the reset command (admin:mfa-reset). Opened from the menu under the admin's name.
 */
class SignInSecurity extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-lock-closed';

    protected static ?string $title = 'Sign-in security';

    protected static ?string $slug = 'sign-in-security';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.pages.sign-in-security';

    public string $code = '';

    /** New recovery codes, in plain text: shown once, right after they are made. */
    #[Locked]
    public array $newCodes = [];

    public function mount(): void
    {
        // Before the migration (run by hand after the deploy) there is no app to show: not found, as before.
        abort_unless(AdminAuthenticator::ready($this->admin()), 404);
    }

    public function isOn(): bool
    {
        return AdminAuthenticator::hasSecret($this->admin());
    }

    public function codesLeft(): int
    {
        return count(AdminAuthenticator::recoveryCodes($this->admin()));
    }

    /** The wrong codes typed: in a row now, in all, and the last one's time. */
    public function failures(): array
    {
        return AdminAuthenticator::failureSummary($this->admin());
    }

    public function passedAt(): ?string
    {
        $note = session(AdminAuthenticator::SESSION);

        return is_array($note) && isset($note['at'])
            ? now()->setTimestamp((int) $note['at'])->diffForHumans()
            : null;
    }

    public function regenerate(): void
    {
        // Only this try's message is shown, never the one before it.
        $this->resetErrorBag();
        $user = $this->admin();
        $this->newCodes = [];

        if (! AdminAuthenticator::hasSecret($user)) {
            $this->addError('code', 'Set up the authenticator app first.');

            return;
        }

        if (($wait = AdminAuthenticator::tooManyTries($user)) !== null) {
            $this->addError('code', AdminAuthenticator::waitMessage($wait));

            return;
        }

        if (! AdminAuthenticator::takeCodeTry($user)) {
            $this->addError('code', 'Codes from the app are off after '.AdminAuthenticator::LOCK_AFTER_FAILURES.' wrong codes in a row. Sign out, then type one of your recovery codes to turn them on again.');
            $this->code = '';

            return;
        }

        if (! AdminAuthenticator::checkCode($user, $this->code)) {
            AdminAuthenticator::codeWrong($user, 'new recovery codes', true);
            $this->addError('code', 'That code is not right. Type the 6 digits the app shows now.');
            $this->code = '';

            return;
        }

        AdminAuthenticator::codeRight($user, tookATry: true);
        $this->code = '';
        $this->newCodes = AdminAuthenticator::newRecoveryCodes($user);
        AdminAuthenticator::log('new recovery codes', $user);
    }

    private function admin(): User
    {
        $user = Filament::auth()->user();
        abort_unless(AdminAuthenticator::appliesTo($user), 403);

        return $user;
    }
}

<?php

namespace App\Filament\Authenticator;

use App\Models\User;
use App\Support\Admin\AdminAuthenticator;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\SimplePage;
use Illuminate\Contracts\Support\Htmlable;

/**
 * The code from the admin's authenticator app, asked once per browser session before the
 * admin (App\Support\Admin\AdminAuthenticator), or one of the recovery codes instead.
 * 5 tries a minute and 20 an hour; a code already used is refused, and each recovery code
 * works once. Kept out of app/Filament/Pages, so it is not a page of the admin's menu.
 */
class ChallengeAuthenticator extends SimplePage
{
    protected string $view = 'filament.authenticator.challenge';

    public string $code = '';

    public string $recoveryCode = '';

    public bool $useRecoveryCode = false;

    public function mount(): void
    {
        $user = $this->admin();
        if (! AdminAuthenticator::hasSecret($user)) {
            $this->redirectRoute(AdminAuthenticator::SET_UP_ROUTE);

            return;
        }
        if (AdminAuthenticator::sessionPassed(request(), $user)) {
            $this->redirect(AdminAuthenticator::pullIntended(request()));
        }
    }

    public function toggleRecoveryCode(): void
    {
        $this->useRecoveryCode = ! $this->useRecoveryCode;
        $this->code = '';
        $this->recoveryCode = '';
        $this->resetErrorBag();
    }

    public function verify(): void
    {
        // Only this try's message is shown, never the one before it.
        $this->resetErrorBag();
        $user = $this->admin();
        if (! AdminAuthenticator::hasSecret($user)) {
            $this->redirectRoute(AdminAuthenticator::SET_UP_ROUTE);

            return;
        }

        $field = $this->useRecoveryCode ? 'recoveryCode' : 'code';
        if (($wait = AdminAuthenticator::tooManyTries($user)) !== null) {
            $this->addError($field, AdminAuthenticator::waitMessage($wait));

            return;
        }

        $passed = $this->useRecoveryCode
            ? AdminAuthenticator::useRecoveryCode($user, $this->recoveryCode)
            : AdminAuthenticator::checkCode($user, $this->code);

        if (! $passed) {
            $this->addError($field, $this->useRecoveryCode
                ? 'That recovery code is not right, or it was already used.'
                : 'That code is not right. Type the 6 digits the app shows now.');
            $this->code = '';
            $this->recoveryCode = '';

            return;
        }

        AdminAuthenticator::markPassed(request(), $user);

        if ($this->useRecoveryCode) {
            $left = AdminAuthenticator::recoveryCodesLeft($user);
            AdminAuthenticator::log('recovery code used', $user, ['left' => $left]);
            Notification::make()
                ->title('You used a recovery code')
                ->body($left.' left. You can make new ones under your name, top right: Sign-in security.')
                ->warning()
                ->persistent()
                ->send();
        }

        $this->redirect(AdminAuthenticator::pullIntended(request()));
    }

    public function getTitle(): string|Htmlable
    {
        return 'Enter your code';
    }

    public function getHeading(): string|Htmlable|null
    {
        return 'Enter your code';
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->useRecoveryCode
            ? 'Type one of the recovery codes you saved. Each one works once.'
            : 'Open the authenticator app on your phone and type the 6-digit code it shows for Listen Admin.';
    }

    protected function getLayoutData(): array
    {
        return [
            ...parent::getLayoutData(),
            'hasDatabaseNotifications' => false,
        ];
    }

    private function admin(): User
    {
        $user = Filament::auth()->user();
        abort_unless(AdminAuthenticator::appliesTo($user), 403);

        return $user;
    }
}

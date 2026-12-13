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
 * works once. After 10 wrong codes from the app in a row, only a recovery code is taken.
 * When the stored secret can no longer be read, it says so and how to reset it, and takes
 * no code. Kept out of app/Filament/Pages, so it is not a page of the admin's menu.
 */
class ChallengeAuthenticator extends SimplePage
{
    protected string $view = 'filament.authenticator.challenge';

    /** When the stored secret can no longer be read. */
    public const UNREADABLE = 'Your authenticator app can no longer be checked: the site\'s secret key changed since you set it up. Clear it from the server (mode admin-mfa-reset of the Server deploy workflow), then set it up again.';

    /** When codes from the app are off after too many wrong ones in a row. */
    public const LOCKED = 'Codes from the app are off after '.AdminAuthenticator::LOCK_AFTER_FAILURES.' wrong codes in a row. Type one of your recovery codes: that turns them on again.';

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
        if (AdminAuthenticator::unreadable($user)) {
            AdminAuthenticator::log('secret cannot be read (the app key changed): reset needed', $user, ['ip' => request()->ip()]);

            return;
        }
        if (AdminAuthenticator::sessionPassed(request(), $user)) {
            $this->redirect(AdminAuthenticator::pullIntended(request()));

            return;
        }
        // Codes from the app are off: start on the recovery code.
        $this->useRecoveryCode = AdminAuthenticator::codesLocked($user);
    }

    /** Whether the stored secret can no longer be read: no code can pass, only the reset helps. */
    public function unreadable(): bool
    {
        return AdminAuthenticator::unreadable($this->admin());
    }

    /** Whether codes from the app are off after too many wrong ones in a row. */
    public function codesLocked(): bool
    {
        return AdminAuthenticator::codesLocked($this->admin());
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
        if (AdminAuthenticator::unreadable($user)) {
            $this->addError($field, self::UNREADABLE);

            return;
        }
        if (($wait = AdminAuthenticator::tooManyTries($user)) !== null) {
            $this->addError($field, AdminAuthenticator::waitMessage($wait));

            return;
        }

        if ($this->useRecoveryCode) {
            $passed = AdminAuthenticator::useRecoveryCode($user, $this->recoveryCode);
        } elseif (! AdminAuthenticator::takeCodeTry($user)) {
            // 10 wrong codes from the app in a row: only a recovery code now.
            $this->code = '';
            $this->useRecoveryCode = true;
            $this->addError('recoveryCode', self::LOCKED);

            return;
        } else {
            $passed = AdminAuthenticator::checkCode($user, $this->code);
        }

        if (! $passed) {
            AdminAuthenticator::codeWrong($user, $this->useRecoveryCode ? 'recovery code' : 'code page', ! $this->useRecoveryCode);
            if (! $this->useRecoveryCode && AdminAuthenticator::codesLocked($user)) {
                $this->code = '';
                $this->useRecoveryCode = true;
                $this->addError('recoveryCode', self::LOCKED);

                return;
            }
            $this->addError($field, $this->useRecoveryCode
                ? 'That recovery code is not right, or it was already used.'
                : 'That code is not right. Type the 6 digits the app shows now.');
            $this->code = '';
            $this->recoveryCode = '';

            return;
        }

        $wrongBefore = AdminAuthenticator::codeRight($user, tookATry: ! $this->useRecoveryCode);
        AdminAuthenticator::markPassed(request(), $user);

        if ($wrongBefore > 0) {
            $last = AdminAuthenticator::failureSummary($user)['last'];
            AdminAuthenticator::log('wrong codes before this right one', $user, ['in_a_row' => $wrongBefore]);
            Notification::make()
                ->title($wrongBefore === 1 ? '1 wrong code was typed before yours' : $wrongBefore.' wrong codes were typed before yours')
                ->body(($last !== null ? 'The last one '.$last->diffForHumans().'. ' : '')
                    .'If that was not you, someone may be signed in as you: change how you sign in and sign out your other devices. Details under your name, top right: Sign-in security.')
                ->danger()
                ->persistent()
                ->send();
        }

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
        return $this->unreadable() ? 'Your authenticator app needs a reset' : 'Enter your code';
    }

    public function getHeading(): string|Htmlable|null
    {
        return $this->getTitle();
    }

    public function getSubheading(): string|Htmlable|null
    {
        if ($this->unreadable()) {
            return null;
        }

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

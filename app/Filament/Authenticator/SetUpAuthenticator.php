<?php

namespace App\Filament\Authenticator;

use App\Models\User;
use App\Support\Admin\AdminAuthenticator;
use Filament\Facades\Filament;
use Filament\Pages\SimplePage;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;

/**
 * Setting up the admin's authenticator app, the first time /admin is opened: first the
 * one-time set-up code made on the server (admin:mfa-enrol or admin:mfa-reset, 30 minutes),
 * so holding the admin's session is not enough to put one's own app on; then a QR code (and
 * the same key to type in by hand), then a code from the app to show it works, then the 8
 * recovery codes, shown this once. Open only while the admin has no app set up: once there
 * is one, changing it takes the reset command (admin:mfa-reset), never this page.
 * Kept out of app/Filament/Pages, so it is not a page of the admin's menu.
 */
class SetUpAuthenticator extends SimplePage
{
    protected string $view = 'filament.authenticator.set-up';

    /** When no set-up code is waiting, or it ended: how to get one. */
    public const NO_ENROL_CODE = 'No set-up code is waiting, or it has ended. Make one on the server (mode admin-mfa-enrol of the Server deploy workflow, with your email): it works for '.AdminAuthenticator::ENROL_MINUTES.' minutes.';

    /** The new secret, sealed with the app key until a code from the app confirms it. */
    #[Locked]
    public ?string $pending = null;

    public string $code = '';

    /** The one-time set-up code made on the server. */
    public string $enrolCode = '';

    /** The recovery codes, in plain text, once the app is confirmed: shown this once. */
    #[Locked]
    public array $recoveryCodes = [];

    #[Locked]
    public string $continueUrl = '';

    public function mount(): void
    {
        $user = $this->admin();
        if (! AdminAuthenticator::ready($user)) {
            // Before the migration there is nowhere to keep the app: the admin opens as before.
            $this->redirect(AdminAuthenticator::pullIntended(request()));

            return;
        }
        if (AdminAuthenticator::hasSecret($user)) {
            $this->redirectRoute(AdminAuthenticator::CHALLENGE_ROUTE);

            return;
        }

        // The set-up code was already given in this session (the page reloaded): straight to the same
        // QR code as before, so the app the admin may already have scanned still matches.
        if (AdminAuthenticator::enrolStillValid($user, AdminAuthenticator::enrolNoted(request(), $user))) {
            $this->showPendingSecret($user);
        }
    }

    /** The set-up code made on the server: right, and within its 30 minutes, it opens the QR code. */
    public function enrol(): void
    {
        $this->resetErrorBag();
        $user = $this->admin();
        if (! AdminAuthenticator::ready($user) || AdminAuthenticator::hasSecret($user)) {
            $this->redirectRoute(AdminAuthenticator::CHALLENGE_ROUTE);

            return;
        }

        if (($wait = AdminAuthenticator::tooManyTries($user)) !== null) {
            $this->addError('enrolCode', AdminAuthenticator::waitMessage($wait));

            return;
        }

        $matched = AdminAuthenticator::checkEnrolCode($user, $this->enrolCode);
        $this->enrolCode = '';
        if ($matched === 'none') {
            $this->addError('enrolCode', self::NO_ENROL_CODE);

            return;
        }
        if ($matched === null) {
            AdminAuthenticator::codeWrong($user, 'set-up code', false);
            $this->addError('enrolCode', 'That set-up code is not right. Type it as the server printed it.');

            return;
        }

        // The QR code already shown for this same set-up code (another tab) stays; a new set-up code gets a new one.
        $noted = request()->session()->get(AdminAuthenticator::ENROL_SESSION);
        $kept = AdminAuthenticator::enrolNoted(request(), $user) === $matched && is_string($noted['pending'] ?? null)
            ? ['pending' => $noted['pending']]
            : [];
        request()->session()->put(AdminAuthenticator::ENROL_SESSION, ['user' => (int) $user->getKey(), 'code' => $matched] + $kept);
        // A new session id: a copy of the session taken before the code is worth nothing after it,
        // so it cannot reach the QR code and put its own app on while the admin scans theirs.
        request()->session()->migrate(true);
        AdminAuthenticator::log('set-up code given', $user, AdminAuthenticator::sessionTrace(request()));
        $this->showPendingSecret($user);
    }

    public function confirm(): void
    {
        // Only this try's message is shown, never the one before it.
        $this->resetErrorBag();
        $user = $this->admin();

        // Only while no app is set up: a call made straight to this action changes nothing then.
        if (! AdminAuthenticator::ready($user) || AdminAuthenticator::hasSecret($user)) {
            $this->redirectRoute(AdminAuthenticator::CHALLENGE_ROUTE);

            return;
        }

        // The set-up code first, still waiting and within its 30 minutes; else back to asking for it.
        $enrol = AdminAuthenticator::enrolNoted(request(), $user);
        if ($this->pending === null || ! AdminAuthenticator::enrolStillValid($user, $enrol)) {
            $this->pending = null;
            $this->code = '';
            $this->addError('enrolCode', self::NO_ENROL_CODE);

            return;
        }

        if (($wait = AdminAuthenticator::tooManyTries($user)) !== null) {
            $this->addError('code', AdminAuthenticator::waitMessage($wait));

            return;
        }

        $pending = $this->pendingSecret($user);
        if ($pending === null) {
            $this->addError('code', 'This page is too old. Reload it and scan the new QR code.');

            return;
        }

        if (! AdminAuthenticator::checkCode($user, $this->code, $pending)) {
            AdminAuthenticator::log('wrong code', $user, ['where' => 'set up', 'ip' => request()->ip()]);
            $this->addError('code', 'That code is not right. Check the app shows Listen Admin, and type the 6 digits it shows now.');
            $this->code = '';

            return;
        }

        $codes = [];
        $saved = DB::transaction(function () use ($user, $pending, $enrol, &$codes): string {
            $fresh = User::query()->whereKey($user->getKey())->lockForUpdate()->first();
            if (! $fresh instanceof User || AdminAuthenticator::hasSecret($fresh)) {
                return 'already';
            }
            // The set-up code is used up here, under the same lock: it sets up one app, once.
            if (! AdminAuthenticator::enrolStillValid($fresh, $enrol)) {
                return 'expired';
            }
            $fresh->forceFill([
                'app_authentication_enrol_code' => null,
                'app_authentication_enrol_expires_at' => null,
                'app_authentication_failures' => 0,
            ]);
            $fresh->saveAppAuthenticationSecret($pending);
            $codes = AdminAuthenticator::newRecoveryCodes($fresh);

            return 'saved';
        });

        if ($saved === 'already') {
            $this->redirectRoute(AdminAuthenticator::CHALLENGE_ROUTE);

            return;
        }
        if ($saved === 'expired') {
            $this->pending = null;
            $this->code = '';
            $this->addError('enrolCode', self::NO_ENROL_CODE);

            return;
        }

        request()->session()->forget(AdminAuthenticator::ENROL_SESSION);
        $user->refresh();
        AdminAuthenticator::markPassed(request(), $user);
        AdminAuthenticator::log('set up', $user, AdminAuthenticator::sessionTrace(request()));

        $this->pending = null;
        $this->code = '';
        $this->recoveryCodes = $codes;
        $this->continueUrl = AdminAuthenticator::pullIntended(request());
    }

    public function getTitle(): string|Htmlable
    {
        return $this->recoveryCodes === [] ? 'Set up your authenticator app' : 'Save your recovery codes';
    }

    public function getHeading(): string|Htmlable|null
    {
        return $this->getTitle();
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->recoveryCodes === []
            ? 'The admin now asks for a 6-digit code from an authenticator app on your phone, once each time you sign in.'
            : 'Each code works once, if you ever lose your phone. They are shown only now.';
    }

    /** The QR code for the app to scan (an SVG picture). */
    public function qrCode(): ?string
    {
        $secret = $this->pending !== null ? $this->pendingSecret($this->admin()) : null;

        return $secret !== null ? AdminAuthenticator::provider()->generateQrCodeDataUri($secret) : null;
    }

    /** The same key, to type into the app by hand, in groups of four. */
    public function manualKey(): ?string
    {
        $secret = $this->pending !== null ? $this->pendingSecret($this->admin()) : null;

        return $secret !== null ? trim(chunk_split($secret, 4, ' ')) : null;
    }

    protected function getLayoutData(): array
    {
        return [
            ...parent::getLayoutData(),
            'hasDatabaseNotifications' => false,
        ];
    }

    /**
     * The secret to scan: the one this session was already shown for its set-up code (kept, sealed,
     * beside the set-up code's note, so a reload shows the same QR code), else a new one.
     */
    private function showPendingSecret(User $user): void
    {
        $kept = request()->session()->get(AdminAuthenticator::ENROL_SESSION.'.pending');
        $this->pending = is_string($kept) ? $kept : null;
        if ($this->pending !== null && $this->pendingSecret($user) !== null) {
            return;
        }

        $this->pending = encrypt([
            'secret' => AdminAuthenticator::provider()->generateSecret(),
            'user' => (int) $user->getKey(),
        ]);
        request()->session()->put(AdminAuthenticator::ENROL_SESSION.'.pending', $this->pending);
    }

    private function pendingSecret(User $user): ?string
    {
        try {
            $pending = decrypt((string) $this->pending);
        } catch (\Throwable) {
            return null;
        }

        return is_array($pending) && (int) ($pending['user'] ?? 0) === (int) $user->getKey() && is_string($pending['secret'] ?? null)
            ? $pending['secret']
            : null;
    }

    private function admin(): User
    {
        $user = Filament::auth()->user();
        abort_unless(AdminAuthenticator::appliesTo($user), 403);

        return $user;
    }
}

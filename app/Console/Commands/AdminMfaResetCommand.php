<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Admin\AdminAuthenticator;
use Illuminate\Console\Command;

/**
 * For when the admin has lost both their phone and their recovery codes: clears their
 * authenticator app (the secret and the recovery codes), so the next visit to /admin asks
 * to set one up again. Run on the server by the owner only (Server deploy workflow, mode
 * admin-mfa-reset). Leaves a line in the logs.
 */
class AdminMfaResetCommand extends Command
{
    protected $signature = 'admin:mfa-reset {email : The admin\'s email address}';

    protected $description = 'Clear an admin\'s authenticator app and recovery codes, so the admin asks to set it up again';

    public function handle(): int
    {
        if (! AdminAuthenticator::columnsExist()) {
            $this->error('The authenticator columns are not in the database yet: run the migrations first.');

            return self::FAILURE;
        }

        $email = mb_strtolower(trim((string) $this->argument('email')));
        if ($email === '' || ! str_contains($email, '@')) {
            $this->error('Give the admin\'s email address.');

            return self::FAILURE;
        }

        $user = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();
        if (! $user instanceof User) {
            $this->error('No account has that email address. Nothing changed.');

            return self::FAILURE;
        }
        if ($user->is_admin !== true) {
            $this->error('That account is not an admin. Nothing changed.');

            return self::FAILURE;
        }

        $had = AdminAuthenticator::hasSecret($user);
        $user->forceFill([
            'app_authentication_secret' => null,
            'app_authentication_recovery_codes' => null,
        ])->save();

        AdminAuthenticator::log('reset from the command line', $user, ['had_app' => $had]);

        $this->info('Cleared the authenticator app of admin #'.$user->getKey().($had ? '' : ' (none was set up).'));
        $this->line('The next visit to /admin asks to set up an authenticator app again, with new recovery codes.');

        return self::SUCCESS;
    }
}

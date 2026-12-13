<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Admin\AdminAuthenticator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * For when the admin has lost both their phone and their recovery codes, or the stored secret
 * can no longer be read (the app key changed): clears their authenticator app (the secret,
 * the recovery codes and the wrong codes in a row) and prints a one-time set-up code, without
 * which the app cannot be set up again (30 minutes). Works on the stored values as they are,
 * never reading them, so it works when they can no longer be read. Run on the server by the
 * owner only (Server deploy workflow, mode admin-mfa-reset). Leaves a line in the logs.
 */
class AdminMfaResetCommand extends Command
{
    protected $signature = 'admin:mfa-reset {email : The admin\'s email address}';

    protected $description = 'Clear an admin\'s authenticator app and recovery codes, and print a set-up code to set it up again';

    public function handle(): int
    {
        $user = AdminMfaEnrolCommand::findAdmin($this);
        if (! $user instanceof User) {
            return self::FAILURE;
        }

        $had = DB::table('users')->where('id', $user->getKey())->whereNotNull('app_authentication_secret')->exists();
        DB::table('users')->where('id', $user->getKey())->update([
            'app_authentication_secret' => null,
            'app_authentication_recovery_codes' => null,
            'app_authentication_failures' => null,
        ]);
        $code = AdminAuthenticator::issueEnrolCode((int) $user->getKey());

        AdminAuthenticator::log('reset from the command line', $user, ['had_app' => $had]);

        $this->info('Cleared the authenticator app of admin #'.$user->getKey().($had ? '.' : ' (none was set up).'));
        AdminMfaEnrolCommand::printCode($this, $code);

        return self::SUCCESS;
    }
}

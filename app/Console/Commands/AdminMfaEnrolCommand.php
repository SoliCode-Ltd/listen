<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Admin\AdminAuthenticator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The one-time set-up code an admin types before setting up their authenticator app, the
 * first time (right after the migration that adds the step). It works for 30 minutes and
 * sets up one app, once; a new one replaces the one before. Refuses when an app is already
 * set up: replacing it takes admin:mfa-reset. Changes nothing else. Run on the server by the
 * owner only (Server deploy workflow, mode admin-mfa-enrol). Leaves a line in the logs.
 */
class AdminMfaEnrolCommand extends Command
{
    protected $signature = 'admin:mfa-enrol {email : The admin\'s email address}';

    protected $description = 'Print a one-time code an admin needs to set up their authenticator app';

    public function handle(): int
    {
        $user = self::findAdmin($this);
        if (! $user instanceof User) {
            return self::FAILURE;
        }

        if (DB::table('users')->where('id', $user->getKey())->whereNotNull('app_authentication_secret')->exists()) {
            $this->error('This admin already has an authenticator app set up. To replace it, use admin:mfa-reset. Nothing changed.');

            return self::FAILURE;
        }

        $code = AdminAuthenticator::issueEnrolCode((int) $user->getKey());
        AdminAuthenticator::log('set-up code made from the command line', $user);
        self::printCode($this, $code);

        return self::SUCCESS;
    }

    /** The admin with this email (the command's argument), or null after saying why not. */
    public static function findAdmin(Command $command): ?User
    {
        if (! AdminAuthenticator::columnsExist()) {
            $command->error('The authenticator columns are not in the database yet: run the migrations first.');

            return null;
        }

        $email = mb_strtolower(trim((string) $command->argument('email')));
        if ($email === '' || ! str_contains($email, '@')) {
            $command->error('Give the admin\'s email address.');

            return null;
        }

        $user = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();
        if (! $user instanceof User) {
            $command->error('No account has that email address. Nothing changed.');

            return null;
        }
        if ($user->is_admin !== true) {
            $command->error('That account is not an admin. Nothing changed.');

            return null;
        }

        return $user;
    }

    public static function printCode(Command $command, string $code): void
    {
        $command->line('Set-up code (works once, for '.AdminAuthenticator::ENROL_MINUTES.' minutes): '.$code);
        $command->line('Open /admin while signed in as this admin, type this code, then scan the QR code with an authenticator app.');
    }
}

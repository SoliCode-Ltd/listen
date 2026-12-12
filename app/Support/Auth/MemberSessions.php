<?php

namespace App\Support\Auth;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A member's saved sessions, on every browser and device. Ending them signs the account
 * out everywhere at once (as a blocked member's end): a password reset does it, so a
 * browser someone else took over loses the account too.
 *
 * Only sessions kept in the database are found (the session table, when there is one);
 * a session kept elsewhere ends on its next page once its password no longer matches
 * (AuthenticateSession, in the web group).
 */
final class MemberSessions
{
    /** Ends the account's saved sessions, all of them, or all but the one named (this browser's own). */
    public static function endAll(User $user, ?string $except = null): void
    {
        $table = (string) config('session.table', 'sessions');
        if (! Schema::hasTable($table)) {
            return;
        }

        DB::table($table)
            ->where('user_id', $user->id)
            ->when($except !== null, fn ($query) => $query->where('id', '!=', $except))
            ->delete();
    }
}

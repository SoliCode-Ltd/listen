<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The admin's authenticator app (App\Support\Admin\AdminAuthenticator): the secret the app
 * makes its 6-digit codes from, and the one-time recovery codes (each kept only as a hash),
 * both encrypted with the app key; the wrong codes given (in a row, in all, and the last
 * one's time), so many wrong codes turn codes from the app off and the admin sees them; and
 * the one-time set-up code made on the server (only its hash) with the time it ends.
 * Empty for every member; only admins ever fill them.
 * Nullable columns only, so adding them changes no row and never blocks the table for long.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            if (! Schema::hasColumn('users', 'app_authentication_secret')) {
                $table->text('app_authentication_secret')->nullable();
            }
            if (! Schema::hasColumn('users', 'app_authentication_recovery_codes')) {
                $table->text('app_authentication_recovery_codes')->nullable();
            }
            if (! Schema::hasColumn('users', 'app_authentication_failures')) {
                $table->unsignedSmallInteger('app_authentication_failures')->nullable();
            }
            if (! Schema::hasColumn('users', 'app_authentication_failures_total')) {
                $table->unsignedInteger('app_authentication_failures_total')->nullable();
            }
            if (! Schema::hasColumn('users', 'app_authentication_failed_at')) {
                $table->timestamp('app_authentication_failed_at')->nullable();
            }
            if (! Schema::hasColumn('users', 'app_authentication_enrol_code')) {
                $table->string('app_authentication_enrol_code')->nullable();
            }
            if (! Schema::hasColumn('users', 'app_authentication_enrol_expires_at')) {
                $table->timestamp('app_authentication_enrol_expires_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            foreach ([
                'app_authentication_enrol_expires_at',
                'app_authentication_enrol_code',
                'app_authentication_failed_at',
                'app_authentication_failures_total',
                'app_authentication_failures',
            ] as $column) {
                if (Schema::hasColumn('users', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
        Schema::table('users', function (Blueprint $table): void {
            if (Schema::hasColumn('users', 'app_authentication_recovery_codes')) {
                $table->dropColumn('app_authentication_recovery_codes');
            }
            if (Schema::hasColumn('users', 'app_authentication_secret')) {
                $table->dropColumn('app_authentication_secret');
            }
        });
    }
};

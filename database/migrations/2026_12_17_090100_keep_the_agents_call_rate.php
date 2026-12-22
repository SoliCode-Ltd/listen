<?php

use App\Models\SiteSetting;
use App\Support\Agents\AgentAccess;
use App\Support\Agents\AgentCost;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/*
 * The voice agents' call rate stays where it is now, as the owner chose when Business went live.
 *
 * Until now the rate followed the plans: Agents → Settings left it empty, and a call minute used
 * the fewest credits that keep 40% on the plan whose credits cost least (2,400 on the live site).
 * Business, added switched off by the migration just before this one, sells the cheapest credits,
 * so switching it on would raise that rate (to 2,600) and give every member fewer call minutes.
 * The rate is saved here, while Business is still off, so call minutes stay as they are.
 * Agents → Settings shows it as fixed; emptying the field there lets it follow the plans again.
 *
 * A rate the admin already fixed is left alone, as is a site with no paid plan yet.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('site_settings') || ! Schema::hasTable('plans') || AgentAccess::rateIsSet()) {
            return;
        }

        $rate = AgentCost::recommendedRate();
        if ($rate === null) {
            return;
        }

        SiteSetting::set('agents_credits_per_minute', (string) $rate, 'agents');
    }

    public function down(): void
    {
        // The saved rate stays: Agents → Settings shows it, and emptying it there follows the plans again.
    }
};

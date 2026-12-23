<?php

namespace App\Console\Commands;

use App\Models\VoiceApology;
use App\Services\Newsletter\ApologyEmail;
use Illuminate\Console\Command;

/**
 * The apology email's switch (ApologyEmail, Emails → Apology): on, off, or where it stands.
 * The same switch as the admin page's "Send the email automatically". It sends nothing
 * itself: the five-minute pass does (listen:apology-emails). Only counts are printed,
 * never a member's name or address.
 */
class ApologySwitchCommand extends Command
{
    protected $signature = 'listen:apology-switch {action=status : on, off or status}';

    protected $description = 'The apology email for a voice that failed twice: on, off or status';

    public function handle(ApologyEmail $email): int
    {
        $action = (string) $this->argument('action');
        if (! in_array($action, ['on', 'off', 'status'], true)) {
            $this->error('Say on, off or status.');

            return self::FAILURE;
        }

        if ($action !== 'status') {
            $email->save(['enabled' => $action === 'on']);
        }

        $this->info('Apology email: '.($email->enabled() ? 'on' : 'off').'.');
        if ($email->enabled() && ($blocker = $email->blocker()) !== null) {
            $this->line('Nothing goes out by itself: '.$blocker);
        }

        if (! VoiceApology::ready()) {
            return self::SUCCESS;
        }

        $states = array_count_values(array_column($email->cases(), 'state'));
        $this->line(sprintf(
            'Members owed one now: %d can go, %d waiting, %d left out.',
            $states[ApologyEmail::STATE_DUE] ?? 0,
            $states[ApologyEmail::STATE_WAITING] ?? 0,
            $states[ApologyEmail::STATE_LEFT_OUT] ?? 0,
        ));

        $kept = VoiceApology::query()
            ->where('created_at', '>=', now()->subDays(30))
            ->selectRaw('status, count(*) as members')
            ->groupBy('status')
            ->pluck('members', 'status');
        $this->line(sprintf(
            'The last 30 days: %d sent, %d left out, %d could not be sent, %d being sent.',
            $kept[VoiceApology::SENT] ?? 0,
            $kept[VoiceApology::SKIPPED] ?? 0,
            $kept[VoiceApology::FAILED] ?? 0,
            $kept[VoiceApology::SENDING] ?? 0,
        ));

        return self::SUCCESS;
    }
}

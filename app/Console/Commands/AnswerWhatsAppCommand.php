<?php

namespace App\Console\Commands;

use App\Services\WhatsApp\WhatsAppReplies;
use App\Support\WhatsApp\WhatsAppAccess;
use App\Support\WhatsApp\WhatsAppLog;
use Illuminate\Console\Command;

/**
 * Every minute: WhatsApp messages the run after Meta's webhook left waiting are answered, and
 * replies Meta could not take a moment ago are sent again (WhatsAppReplies::sweep).
 */
class AnswerWhatsAppCommand extends Command
{
    protected $signature = 'agents:whatsapp';

    protected $description = 'Answer WhatsApp messages still waiting and send replies Meta could not take';

    public function handle(WhatsAppReplies $replies): int
    {
        // Nothing to do before the WhatsApp tables exist (a deploy just ahead of its migration).
        if (! WhatsAppAccess::ready()) {
            return self::SUCCESS;
        }
        try {
            $done = array_filter($replies->sweep());
        } catch (\Throwable $e) {
            // Never the error's own words: they may hold a customer's message or number.
            WhatsAppLog::error('WhatsApp: the minute\'s run stopped.', $e);

            return self::FAILURE;
        }
        if ($done !== []) {
            $this->info(implode(', ', array_map(fn (string $what, int $n): string => "{$what}: {$n}", array_keys($done), $done)));
        }

        return self::SUCCESS;
    }
}

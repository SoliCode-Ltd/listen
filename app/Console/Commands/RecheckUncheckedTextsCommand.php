<?php

namespace App\Console\Commands;

use App\Models\AudioGeneration;
use App\Services\BlockedGenerationLogger;
use App\Services\ContentSafety\TextContentCheck;
use App\Services\ProfanityFilter;
use App\Support\HiddenAudio;
use App\Support\SpeechText;
use Illuminate\Console\Command;

/**
 * Reads again the texts whose content check could not be done when their voice was
 * made (the text model did not answer, so the voice was made rather than held up:
 * App\Services\ContentSafety\TextContentCheck).
 *
 * A text that is fine is marked so. A text that should have been refused has its voice
 * hidden from the member at once (App\Support\HiddenAudio: the file leaves the public
 * disk and stays for the admin) and is added to the admin's list of refused texts,
 * where it counts like any other refusal. Nothing is charged back or forth here.
 *
 * Runs every five minutes (routes/console.php), a few texts a run, and stops for this
 * run as soon as the reader does not answer again.
 */
class RecheckUncheckedTextsCommand extends Command
{
    protected $signature = 'listen:recheck-unchecked-texts {--limit=30 : Most texts to read in one run}';

    protected $description = 'Read again the texts whose content check could not be done, and hide a voice that should not have been made.';

    /** A text still unread after this long is left as it is. */
    public const DAYS = 3;

    public function handle(TextContentCheck $check, BlockedGenerationLogger $refusals): int
    {
        if (! HiddenAudio::ready() || ! TextContentCheck::enabled()) {
            return self::SUCCESS;
        }

        $waiting = AudioGeneration::query()
            ->where('content_check', TextContentCheck::UNCHECKED)
            ->where('created_at', '>=', now()->subDays(self::DAYS))
            ->orderBy('id')
            ->limit(max(1, (int) $this->option('limit')))
            ->get();

        $allowed = 0;
        $hidden = 0;
        foreach ($waiting as $generation) {
            $ruling = $check->check($generation->input_text, $generation->style_prompt);
            // With the member's saved pronunciations, the text the voice read is read too: by the word
            // list first (a spelling joined to a letter can build a listed word), then by the reader.
            $spoken = $ruling['verdict'] === TextContentCheck::ALLOWED ? $this->spokenText($generation) : null;
            $wordMatch = null;
            if ($spoken !== null) {
                // Not for a translated voice: a listed word the translation brought in is not the member's.
                $words = app(ProfanityFilter::class);
                $wordMatch = $generation->translate || $words->containsProfanity((string) $generation->input_text) ? null : $words->firstMatch($spoken);
                $ruling = $wordMatch !== null
                    ? ['verdict' => TextContentCheck::REFUSED, 'category' => 'words', 'reason' => 'A refused word in the text the voice read.']
                    : $check->check($spoken, $generation->style_prompt);
            }
            if ($ruling['verdict'] === TextContentCheck::UNCHECKED) {
                $this->line('The reader did not answer; the rest waits for the next run.');
                break;
            }

            $generation->forceFill(['content_check' => $ruling['verdict']])->saveQuietly();
            if ($ruling['verdict'] === TextContentCheck::ALLOWED) {
                $allowed++;

                continue;
            }

            $made = $generation->status === 'done';
            if ($made) {
                HiddenAudio::hide($generation, null, 'Hidden automatically: the content check refused its text on a later reading.');
                $hidden++;
            }
            $refusals->logFromContentCheck($generation, $ruling, $made, $spoken, $wordMatch);
        }

        $this->line("Read again: {$allowed} allowed, {$hidden} hidden.");

        return self::SUCCESS;
    }

    /**
     * What the voice read, when the member's saved words changed it: as it was kept on the voice
     * (settings_snapshot.spoken_text, marked by settings_snapshot.pronounce), or else the typed
     * text with the member's saved words as they are now (App\Support\SpeechText::forVoice,
     * nothing while the feature is off for them). Null when their words changed nothing: a text
     * only smoothing or a translation changed is not read a second time.
     */
    private function spokenText(AudioGeneration $generation): ?string
    {
        $kept = data_get($generation->settings_snapshot, 'spoken_text');
        $theirs = data_get($generation->settings_snapshot, 'pronounce');
        if (is_array($theirs) && $theirs !== [] && is_string($kept) && trim($kept) !== '') {
            return trim($kept) !== trim((string) $generation->input_text) ? $kept : null;
        }
        if (! $generation->user_id) {
            return null;
        }
        $speakers = $generation->is_dialogue ? array_column((array) (($generation->dialogue_metadata ?? [])['speakers'] ?? []), 'name') : [];
        $forVoice = SpeechText::forVoice((string) $generation->input_text, $generation->target_language, (int) $generation->user_id, array_map('strval', $speakers));

        return $forVoice['keep'] !== [] ? $forVoice['text'] : null;
    }
}

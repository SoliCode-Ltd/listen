<?php

namespace App\Console\Commands;

use App\Models\Agent;
use App\Models\AgentWidget;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\Agents\GeminiClient;
use App\Services\Agents\LiveSession;
use App\Support\Agents\AgentInstructions;
use App\Support\Agents\AgentVoices;
use App\Support\Agents\HouseAgent;
use Illuminate\Console\Command;

/**
 * Listen's own agents: one Arabic (Egyptian), one English. Running it again
 * updates what they know (it follows the plans) and keeps what the owner chose
 * in the dashboard (the voice, dialect, a pause, the name and words), and it
 * never makes a second pair. Their call buttons sit on Listen's public pages, opposite the
 * WhatsApp button, and their calls are on Listen (HouseAgent).
 */
class HouseAgentCommand extends Command
{
    protected $signature = 'agents:house {--owner= : the admin who owns them (email); the first admin otherwise} {--off : take them off the pages} {--knowledge : only rewrite what the agents already set up know (every hour), nothing else}
        {--print : print the guide they would be given now, without saving it}
        {--check : make a one-use call key with each agent\'s whole call setup, to see it is taken (no call, no audio)}';

    protected $description = 'Set up (or update) Listen\'s own voice agents for its public pages';

    /** A new guide shorter than this share of the one saved is taken for a failed read and not saved. */
    private const SHORTEST_SHARE = 0.8;

    public function handle(): int
    {
        if ($this->option('print')) {
            // Before a full run: whether each agent is on the pages, and whose words it has (a full
            // run gives Listen's new words only to an agent that still has Listen's).
            $saved = json_decode((string) SiteSetting::get(HouseAgent::SETTING, ''), true) ?: [];
            foreach (['ar', 'en'] as $language) {
                $agent = isset($saved[$language]['agent']) ? Agent::query()->where('public_id', $saved[$language]['agent'])->first() : null;
                $this->line($agent
                    ? sprintf('%s: %s, %s, on the pages: %s, words: %s', $language, $agent->public_id, $agent->status, HouseAgent::for($language) ? 'yes' : 'no', HouseAgent::textsUntouched($agent) ? 'Listen\'s' : 'the owner\'s (kept)')
                    : "{$language}: not set up");
            }
            foreach (['ar', 'en'] as $language) {
                $sheet = HouseAgent::knowledge($language);
                $this->line("===== {$language}: ".mb_strlen($sheet).' characters (up to '.HouseAgent::MAX_KNOWLEDGE_CHARS.' go into a call)');
                $this->line($sheet);
            }

            return self::SUCCESS;
        }
        if ($this->option('check')) {
            return $this->checkSetups();
        }
        if ($this->option('knowledge')) {
            return $this->knowledgeOnly();
        }
        if ($this->option('off')) {
            SiteSetting::set(HouseAgent::SETTING, '', 'agents');
            $this->info('Listen\'s agents are off the pages.');

            return self::SUCCESS;
        }

        $owner = $this->option('owner')
            ? User::where('email', (string) $this->option('owner'))->first()
            : User::where('is_admin', true)->orderBy('id')->first();
        if (! $owner) {
            $this->error('No admin to own Listen\'s agents.');

            return self::FAILURE;
        }

        $saved = json_decode((string) SiteSetting::get(HouseAgent::SETTING, ''), true) ?: [];
        $out = [];
        foreach (['ar', 'en'] as $language) {
            $agent = isset($saved[$language]['agent']) ? Agent::withTrashed()->where('public_id', $saved[$language]['agent'])->first() : null;
            if (! $agent || (int) $agent->user_id !== (int) $owner->id) {
                $agent = new Agent(['user_id' => $owner->id]);
            }
            if ($agent->trashed()) {
                $agent->restore();
            }

            $ar = $language === 'ar';
            $existing = $agent->exists;
            // The voice the owner picked stays; the first time (or when it is gone), a woman's voice.
            $voice = $existing && $agent->speaker_id ? AgentVoices::find((string) $agent->speaker_id, $language, $ar) : null;
            $voice = $voice ?: $this->voice($language);
            // Its name and words are the owner's once changed; until then they are Listen's, for its voice.
            $ownWords = $existing && ! HouseAgent::textsUntouched($agent);
            $agent->fill([
                'business_name' => $ar ? 'إسمع' : 'Listen',
                'business_type' => 'services',
                'jobs' => ['answer', 'leads', 'support'],
                'website_url' => url('/'),
                'language' => $language,
                'dialect' => $existing && $agent->dialect ? $agent->dialect : ($ar ? 'ar-EG' : null),
                'speaker_id' => $voice['id'] ?? null,
                'live_voice' => $voice['voice'] ?? 'Achernar',
                'knowledge' => HouseAgent::knowledgeFor($agent, $language),
                // Paused by the owner, it stays paused.
                'status' => $existing && $agent->status === Agent::PAUSED ? Agent::PAUSED : Agent::LIVE,
                'max_call_seconds' => HouseAgent::MAX_SECONDS,
                'settings' => array_merge($agent->settings ?? [], ['house' => $language]),
            ]);
            if (! $ownWords) {
                HouseAgent::applyTexts($agent, $voice);
            }
            if (! $agent->went_live_at) {
                $agent->went_live_at = now();
            }
            $agent->save();

            $widget = $agent->mainWidget();
            $widget->forceFill([
                // Opposite the WhatsApp button, and only on Listen's own website.
                'appearance' => array_merge($widget->appearance ?? [], ['position' => 'start']),
                'allowed_origins' => array_values(array_filter([AgentWidget::normalizeOrigin(url('/'))])),
                'enabled' => true,
                'link_enabled' => true,
            ])->save();

            $out[$language] = ['agent' => $agent->public_id, 'key' => $widget->public_key, 'slug' => $widget->slug];
            $this->line(sprintf('%s: %s (%s), voice %s, %d characters of knowledge, words: %s', $language, $agent->public_id, $widget->slug, $voice['name'] ?? $agent->live_voice, mb_strlen((string) $agent->knowledge), $ownWords ? 'the owner\'s (kept)' : 'Listen\'s'));
        }

        SiteSetting::set(HouseAgent::SETTING, json_encode($out), 'agents');
        $this->info('Listen\'s agents are on the public pages.');

        return self::SUCCESS;
    }

    /**
     * What the agents set up know, rewritten from the plans, prices and features as they are now,
     * with the owner's corrections kept: their voice, words, state and call buttons stay as they
     * are, agents taken off the pages stay off, and none is made or brought back.
     */
    private function knowledgeOnly(): int
    {
        $saved = json_decode((string) SiteSetting::get(HouseAgent::SETTING, ''), true) ?: [];
        foreach (['ar', 'en'] as $language) {
            $agent = isset($saved[$language]['agent']) ? Agent::query()->where('public_id', $saved[$language]['agent'])->first() : null;
            if (! $agent) {
                continue;
            }
            try {
                $sheet = HouseAgent::knowledge($language);
            } catch (\Throwable $e) {
                report($e);
                $this->warn("{$language}: not rewritten (the guide could not be read).");

                continue;
            }
            // A part of the guide that failed to read makes it much shorter: the saved one stays (a
            // guide made much shorter on purpose is saved by running the command without --knowledge).
            $old = HouseAgent::sheetOf($agent);
            if ($old !== '' && mb_strlen($sheet) < self::SHORTEST_SHARE * mb_strlen($old)) {
                $this->warn(sprintf('%s: not rewritten (%d characters instead of %d).', $language, mb_strlen($sheet), mb_strlen($old)));

                continue;
            }
            $knowledge = HouseAgent::knowledgeFor($agent, $language, $sheet);
            if ($knowledge !== (string) $agent->knowledge) {
                $agent->knowledge = $knowledge;
                $agent->save();
            }
            $this->line(sprintf('%s: %d characters of knowledge', $language, mb_strlen($knowledge)));
        }

        return self::SUCCESS;
    }

    /**
     * Each agent's whole call setup (its instructions with all it knows) locked into a one-use call
     * key, as a real call makes it: a setup the voice service will not take would leave its call
     * button dead. The key is never used: no call is made and no audio is spoken.
     */
    private function checkSetups(): int
    {
        $saved = json_decode((string) SiteSetting::get(HouseAgent::SETTING, ''), true) ?: [];
        $ok = true;
        foreach (['ar', 'en'] as $language) {
            $agent = isset($saved[$language]['agent']) ? Agent::query()->where('public_id', $saved[$language]['agent'])->first() : null;
            if (! $agent) {
                $this->line("{$language}: not set up");

                continue;
            }
            $setup = LiveSession::setupFor($agent);
            $instructions = (string) data_get($setup, 'systemInstruction.parts.0.text', '');
            $key = app(GeminiClient::class)->liveToken($setup, 60);
            $ok = $ok && $key !== null;
            $this->line(sprintf('%s: %d characters of knowledge (up to %d go into a call), %d characters of instructions, call key %s',
                $language, mb_strlen((string) $agent->knowledge), AgentInstructions::knowledgeLimit($agent), mb_strlen($instructions), $key !== null ? 'made' : 'NOT made'));
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    /** A woman's voice: Egyptian for the Arabic agent, the first English one otherwise. */
    private function voice(string $language): ?array
    {
        $voices = AgentVoices::all($language, $language === 'ar');
        foreach ($voices as $v) {
            if ($v['gender'] === 'female' && ($language !== 'ar' || str_starts_with((string) $v['dialect'], 'ar-EG'))) {
                return $v;
            }
        }

        return $voices[0] ?? null;
    }
}

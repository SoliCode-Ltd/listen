<?php

/*
 * Read-only: is "members' pronunciations" (the «النطق» panel) used, and does it seem to help?
 *
 * The setting (Admin → TTS Settings, tts_pronunciations) and when it last changed; how many
 * members saved a word, how many words, words per member, Arabic or English words, spoken forms
 * with vowel marks or respelled, saves by week, how many of those members pay. Then, for the
 * voices of the last N days (default 60) made by members with saved words: which voices' texts
 * held one of their words (saved before the voice), whether the word was applied, and for those
 * against the members' other voices the thumbs (voice_ratings) and how often the same text was
 * made again within 10 minutes. Counts only: never a member's text, word, name, email or id.
 * Admins and the test member (8215) are left out of the main numbers and counted on their own.
 * On MySQL the session is switched to READ ONLY before any query runs.
 *
 *   ssh user@host 'cd ~/public_html && STATS_DAYS=60 php' < scripts/stats/pronunciation_use.php
 */

use App\Support\Pronunciations;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

ini_set('display_errors', 'stderr');
ini_set('memory_limit', '512M');

$root = getcwd();
if (! is_file($root.'/artisan')) {
    fwrite(STDERR, "Run this from the Laravel app root (no artisan file in {$root}).\n");
    exit(1);
}

require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
}

$days = max(1, min(90, (int) (getenv('STATS_DAYS') ?: 60)));
$since = Carbon::now()->subDays($days);
$out = ['generated_at' => Carbon::now()->toIso8601String(), 'days' => $days];
$section = function (string $name, callable $fn) use (&$out): void {
    try {
        $out[$name] = $fn();
    } catch (Throwable $e) {
        $out[$name] = ['error' => mb_substr(get_class($e).': '.$e->getMessage(), 0, 300)];
    }
};
$has = fn (string $table, ?string $column = null): bool => Schema::hasTable($table) && ($column === null || Schema::hasColumn($table, $column));
$TEST_MEMBER = 8215;

if (! $has('pronunciations')) {
    echo json_encode($out + ['error' => 'no pronunciations table']), "\n";
    exit(0);
}

// --- The setting -------------------------------------------------------------------------------
$section('setting', function () use ($has) {
    $rows = DB::table('site_settings')
        ->whereIn('key', ['tts_pronunciations', 'tts_auto_readings', 'tts_auto_readings_members', 'tts_keep_words'])
        ->get(['key', 'value', 'created_at', 'updated_at']);
    $o = [];
    foreach ($rows as $r) {
        $value = (string) $r->value;
        $o[$r->key] = [
            // The members list is ids: only its length.
            'value' => $r->key === 'tts_auto_readings_members' ? 'list of '.count(array_filter(preg_split('/[\s,]+/', $value) ?: [])) : mb_substr($value, 0, 10),
            'created_at' => (string) $r->created_at,
            'updated_at' => (string) $r->updated_at,
        ];
    }
    $o['tts_pronunciations_saved'] = isset($o['tts_pronunciations']);
    $o['note'] = 'updated_at is the last change only; no history of earlier switches is kept. Not saved means off (the default).';

    return $o;
});

// --- Who is who --------------------------------------------------------------------------------
$adminIds = $has('users', 'is_admin') ? DB::table('users')->where('is_admin', true)->pluck('id')->map(fn ($v) => (int) $v)->all() : [];
$excluded = array_flip(array_merge($adminIds, [$TEST_MEMBER]));

$payingIds = [];
$trialIds = [];
$appPaidIds = [];
try {
    if ($has('billing_subscriptions')) {
        $payingIds = DB::table('billing_subscriptions')->whereIn('stripe_status', ['active', 'past_due'])
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->distinct()->pluck('user_id')->map(fn ($v) => (int) $v)->all();
        $trialIds = DB::table('billing_subscriptions')->where('stripe_status', 'trialing')
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->distinct()->pluck('user_id')->map(fn ($v) => (int) $v)->all();
    }
    if ($has('subscriptions') && $has('plans', 'price_cents')) {
        $appPaidIds = DB::table('subscriptions')->join('plans', 'plans.id', '=', 'subscriptions.plan_id')
            ->where('subscriptions.status', 'active')->where('plans.price_cents', '>', 0)
            ->distinct()->pluck('subscriptions.user_id')->map(fn ($v) => (int) $v)->all();
    }
} catch (Throwable $e) {
    $out['paying_error'] = mb_substr($e->getMessage(), 0, 200);
}
$payingIds = array_flip($payingIds);
$trialIds = array_flip($trialIds);
$appPaidIds = array_flip($appPaidIds);
$payKind = function (int $id) use ($payingIds, $trialIds, $appPaidIds): string {
    return isset($payingIds[$id]) ? 'paying_card' : (isset($trialIds[$id]) ? 'trial' : (isset($appPaidIds[$id]) ? 'paid_plan_other_payment' : 'free'));
};

// --- The saved words ---------------------------------------------------------------------------
$MARKS = '/[\x{064B}-\x{065F}\x{0670}]/u';
$bare = static fn (string $s): string => (string) preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $s);
$keyOf = static function (string $w) use ($bare): string {
    $w = strtr($bare($w), ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ى' => 'ي', 'ة' => 'ه']);

    return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $w)));
};

$all = DB::table('pronunciations')->orderBy('id')->limit(50000)->get(['id', 'user_id', 'word', 'spoken', 'created_at', 'updated_at']);
$byUser = [];
foreach ($all as $p) {
    $byUser[(int) $p->user_id][] = $p;
}

$section('words', function () use ($all, $byUser, $excluded, $MARKS, $bare, $keyOf, $payKind) {
    $count = function (iterable $rows) use ($MARKS, $bare, $keyOf): array {
        $o = [
            'words' => 0,
            'word_script' => ['arabic' => 0, 'latin' => 0, 'both' => 0, 'other' => 0],
            'word_has_spaces' => 0,
            'word_written_with_marks' => 0,
            'spoken_kind' => ['vowel_marks_only' => 0, 'respelled_no_marks' => 0, 'respelled_with_marks' => 0, 'same_as_word' => 0],
            'spoken_script' => ['arabic' => 0, 'latin' => 0, 'both' => 0, 'other' => 0],
            'edited_after_saving' => 0,
        ];
        $script = function (string $s): string {
            $ar = (bool) preg_match('/\p{Arabic}/u', $s);
            $la = (bool) preg_match('/\p{Latin}/u', $s);

            return $ar && $la ? 'both' : ($ar ? 'arabic' : ($la ? 'latin' : 'other'));
        };
        foreach ($rows as $p) {
            $w = (string) $p->word;
            $s = (string) $p->spoken;
            $o['words']++;
            $o['word_script'][$script($w)]++;
            $o['spoken_script'][$script($s)]++;
            if (preg_match('/\s/u', trim($w))) {
                $o['word_has_spaces']++;
            }
            if (preg_match($MARKS, $w)) {
                $o['word_written_with_marks']++;
            }
            $sameLetters = $keyOf($w) === $keyOf($s);
            $marked = (bool) preg_match($MARKS, $s);
            if ($sameLetters && $bare($s) === $s && $s === $w) {
                $o['spoken_kind']['same_as_word']++;
            } elseif ($sameLetters) {
                $o['spoken_kind'][$marked ? 'vowel_marks_only' : 'same_as_word']++;
            } else {
                $o['spoken_kind'][$marked ? 'respelled_with_marks' : 'respelled_no_marks']++;
            }
            if ((string) $p->updated_at !== (string) $p->created_at) {
                $o['edited_after_saving']++;
            }
        }

        return $o;
    };

    $members = array_diff_key($byUser, $excluded);
    $staff = array_intersect_key($byUser, $excluded);
    $hist = ['1' => 0, '2' => 0, '3-5' => 0, '6-10' => 0, '11-25' => 0, '26-50' => 0, '51-200' => 0];
    $pay = ['paying_card' => 0, 'trial' => 0, 'paid_plan_other_payment' => 0, 'free' => 0];
    $payWords = ['paying_card' => 0, 'trial' => 0, 'paid_plan_other_payment' => 0, 'free' => 0];
    foreach ($members as $uid => $rows) {
        $n = count($rows);
        $hist[match (true) { $n === 1 => '1', $n === 2 => '2', $n <= 5 => '3-5', $n <= 10 => '6-10', $n <= 25 => '11-25', $n <= 50 => '26-50', default => '51-200' }]++;
        $k = $payKind((int) $uid);
        $pay[$k]++;
        $payWords[$k] += $n;
    }

    $weeks = [];
    $first = null;
    $last = null;
    foreach ($all as $p) {
        if (isset($excluded[(int) $p->user_id])) {
            continue;
        }
        $at = Carbon::parse($p->created_at);
        $weeks[$at->copy()->startOfWeek()->toDateString()] = ($weeks[$at->copy()->startOfWeek()->toDateString()] ?? 0) + 1;
        $first = $first === null || $at->lt($first) ? $at : $first;
        $last = $last === null || $at->gt($last) ? $at : $last;
    }
    ksort($weeks);

    $memberRows = array_merge(...array_values($members ?: [[]]));
    $staffRows = array_merge(...array_values($staff ?: [[]]));

    return [
        'members_with_words' => count($members),
        'members' => $count($memberRows),
        'words_per_member' => $hist,
        'members_by_payment' => $pay,
        'words_by_payment' => $payWords,
        'saves_by_week_starting' => $weeks,
        'first_save' => $first?->toDateString(),
        'last_save' => $last?->toDateString(),
        'admins_and_test_member' => ['accounts_with_words' => count($staff), 'words' => count($staffRows)],
        'note' => 'Deleted words leave no trace, so these are the words saved now. "same_as_word" is a word saved as it is written (nothing to change).',
    ];
});

// --- Their voices ------------------------------------------------------------------------------
$pattern = static function (string $word) use ($bare): ?string {
    if (class_exists(Pronunciations::class) && method_exists(Pronunciations::class, 'pattern')) {
        return Pronunciations::pattern($word);
    }
    $b = trim($bare($word));
    if ($b === '') {
        return null;
    }
    $body = '';
    foreach (mb_str_split($b) as $c) {
        $body .= match (true) {
            str_contains('اأإآٱ', $c) => '[اأإآٱ]',
            str_contains('يى', $c) => '[يى]',
            str_contains('هة', $c) => '[هة]',
            (bool) preg_match('/\s/u', $c) => '\s+',
            default => preg_quote($c, '/'),
        }.'[\x{064B}-\x{065F}\x{0670}\x{0640}]*';
    }

    return '/(?<![\p{L}\p{M}\p{N}])'.$body.'(?![\p{L}\p{M}\p{N}])/iu';
};
$TAG = '/(<[^<>\n]{1,40}>|\[[^\[\]\n]{1,40}\])/u';
$withoutTags = static fn (string $t): string => (string) preg_replace($TAG, ' ', $t);

// Each member's words, with their compiled pattern and when they were saved.
$entries = [];
foreach (array_diff_key($byUser, $excluded) as $uid => $rows) {
    foreach ($rows as $p) {
        $re = $pattern((string) $p->word);
        if ($re === null || @preg_match($re, '') === false) {
            continue;
        }
        // The same Arabic word with a letter joined in front (ال، و، ب، ل، ف، ك): whole-word matching
        // leaves it as written, so «العلم» is not said the way «علم» was saved.
        $lead = '/(?<![\p{L}\p{M}\p{N}])';
        $prefixed = null;
        if (preg_match('/^\p{Arabic}/u', trim((string) $p->word)) && ! preg_match('/^[اأ]ل/u', $bare(trim((string) $p->word))) && str_starts_with($re, $lead)) {
            $prefixed = $lead.'(?:[وفبلك]?[اأ]ل|لل|[وفبلك])'.substr($re, strlen($lead));
            if (@preg_match($prefixed, '') === false) {
                $prefixed = null;
            }
        }
        $entries[$uid][] = ['re' => $re, 'prefixed' => $prefixed, 'spoken' => (string) $p->spoken, 'word' => (string) $p->word, 'at' => Carbon::parse($p->created_at)];
    }
}
$userIds = array_keys($entries);

$setting = DB::table('site_settings')->where('key', 'tts_pronunciations')->first(['value', 'updated_at']);
$offSince = ($setting && (string) $setting->value !== '1' && $setting->updated_at) ? Carbon::parse($setting->updated_at) : null;
$onSince = ($setting && (string) $setting->value === '1' && $setting->updated_at) ? Carbon::parse($setting->updated_at) : null;

// $voices[] = [kind, id, uid, at, done, hash, settings, group, applied, translate, api]
$voices = [];
$cap = 20000;
$truncated = false;
$classify = function (string $text, ?string $spokenText, int $uid, Carbon $at) use ($entries, $withoutTags, $bare): array {
    $plain = $withoutTags($text);
    $found = [];
    $foundBefore = [];
    foreach ($entries[$uid] ?? [] as $e) {
        if (! preg_match($e['re'], $plain)) {
            continue;
        }
        if ($e['at']->lte($at)) {
            $found[] = $e;
        } else {
            $foundBefore[] = $e;
        }
    }
    if ($found === []) {
        if ($foundBefore === []) {
            foreach ($entries[$uid] ?? [] as $e) {
                if ($e['prefixed'] !== null && $e['at']->lte($at) && preg_match($e['prefixed'], $plain)) {
                    return ['only_with_a_joined_letter', null, false];
                }
            }
        }

        return [$foundBefore === [] ? 'no_word' : 'word_saved_later', null, false];
    }
    // Would saying it their way change the text at all? (a word already written that way changes nothing)
    $changes = false;
    foreach ($found as $e) {
        preg_match_all($e['re'], $plain, $m);
        foreach ($m[0] as $as) {
            if ($as !== $e['spoken']) {
                $changes = true;
            }
        }
    }
    // Was it applied? Only seen when what the voice read was kept (it differs from the text).
    $applied = null;
    if ($changes) {
        $applied = false;
        if ($spokenText !== null && $spokenText !== '') {
            foreach ($found as $e) {
                if ($e['spoken'] !== '' && mb_strpos($spokenText, $e['spoken']) !== false && mb_strpos($text, $e['spoken']) === false) {
                    $applied = true;
                    break;
                }
            }
        }
    }

    return ['word', $applied, $changes];
};

$section('voice_scan', function () use (&$voices, &$truncated, $cap, $userIds, $since, $has, $classify) {
    if ($userIds === []) {
        return ['voices_read' => 0];
    }
    $read = ['audio' => 0, 'demo' => 0];
    $cols = ['id', 'user_id', 'created_at', 'status', 'input_text', 'settings_snapshot', 'voice_name', 'dialect', 'performance_style', 'emotion', 'speed', 'translate'];
    if ($has('audio_generations', 'api_key_id')) {
        $cols[] = 'api_key_id';
    }
    foreach (array_chunk($userIds, 200) as $ids) {
        DB::table('audio_generations')->whereIn('user_id', $ids)->where('created_at', '>=', $since)
            ->select($cols)->orderBy('id')
            ->chunkById(500, function ($chunk) use (&$voices, &$truncated, &$read, $cap, $classify) {
                foreach ($chunk as $g) {
                    if (count($voices) >= $cap) {
                        $truncated = true;

                        return false;
                    }
                    $read['audio']++;
                    $text = (string) $g->input_text;
                    $snap = json_decode((string) ($g->settings_snapshot ?? ''), true);
                    $snap = is_array($snap) ? $snap : [];
                    $at = Carbon::parse($g->created_at);
                    [$group, $applied, $changes] = $classify($text, isset($snap['spoken_text']) ? (string) $snap['spoken_text'] : null, (int) $g->user_id, $at);
                    $voices[] = [
                        'kind' => 'audio', 'id' => (int) $g->id, 'uid' => (int) $g->user_id, 'at' => $at,
                        'done' => (string) $g->status === 'done',
                        'hash' => md5(trim($text)),
                        'settings' => md5(json_encode([$g->voice_name, $g->dialect, $g->performance_style, $g->emotion, (string) $g->speed])),
                        'group' => $group, 'applied' => $applied, 'changes' => $changes,
                        'translate' => (bool) $g->translate, 'api' => ! empty($g->api_key_id ?? null),
                    ];
                }
            });
    }
    if ($has('demo_voice_generations', 'user_id')) {
        foreach (array_chunk($userIds, 200) as $ids) {
            DB::table('demo_voice_generations')->whereIn('user_id', $ids)->where('created_at', '>=', $since)
                ->select(['id', 'user_id', 'created_at', 'input_text', 'speech_text', 'audio_path', 'voice_name', 'dialect', 'performance_style', 'emotion', 'speed', 'translate'])
                ->orderBy('id')
                ->chunkById(500, function ($chunk) use (&$voices, &$truncated, &$read, $cap, $classify) {
                    foreach ($chunk as $g) {
                        if (count($voices) >= $cap) {
                            $truncated = true;

                            return false;
                        }
                        $read['demo']++;
                        $text = (string) $g->input_text;
                        $at = Carbon::parse($g->created_at);
                        [$group, $applied, $changes] = $classify($text, $g->speech_text !== null ? (string) $g->speech_text : null, (int) $g->user_id, $at);
                        $voices[] = [
                            'kind' => 'demo', 'id' => (int) $g->id, 'uid' => (int) $g->user_id, 'at' => $at,
                            'done' => trim((string) $g->audio_path) !== '',
                            'hash' => md5(trim($text)),
                            'settings' => md5(json_encode([$g->voice_name, $g->dialect, $g->performance_style, $g->emotion, (string) $g->speed])),
                            'group' => $group, 'applied' => $applied, 'changes' => $changes,
                            'translate' => (bool) $g->translate, 'api' => false,
                        ];
                    }
                });
        }
    }

    return ['voices_read' => $read, 'cap' => $cap, 'truncated' => $truncated];
});

$section('voices', function () use (&$voices, $has, $offSince, $onSince, $payKind) {
    if ($voices === []) {
        return ['note' => 'no voices from members with saved words in the window'];
    }

    // Remade: a later finished voice by the same member with the same text within 10 minutes.
    $byUser = [];
    foreach ($voices as $i => $v) {
        $byUser[$v['uid']][] = $i;
    }
    foreach ($byUser as $list) {
        usort($list, fn ($a, $b) => $voices[$a]['at'] <=> $voices[$b]['at'] ?: $voices[$a]['id'] <=> $voices[$b]['id']);
        $n = count($list);
        for ($x = 0; $x < $n; $x++) {
            $v = &$voices[$list[$x]];
            $v['remade'] = null;
            if (! $v['done']) {
                unset($v);

                continue;
            }
            for ($y = $x + 1; $y < $n; $y++) {
                $w = $voices[$list[$y]];
                if ($w['at']->diffInSeconds($v['at'], true) > 600) {
                    break;
                }
                if ($w['hash'] === $v['hash']) {
                    $v['remade'] = $w['settings'] === $v['settings'] ? 'same_settings' : 'other_settings';
                    break;
                }
            }
            unset($v);
        }
    }

    // Ratings for these voices.
    $ratings = [];
    $ratingsSince = null;
    if ($has('voice_ratings')) {
        $ratingsSince = DB::table('voice_ratings')->min('rated_at');
        foreach (['audio', 'demo'] as $kind) {
            $ids = array_values(array_map(fn ($v) => $v['id'], array_filter($voices, fn ($v) => $v['kind'] === $kind)));
            foreach (array_chunk($ids, 1000) as $chunk) {
                foreach (DB::table('voice_ratings')->where('clip_kind', $kind)->whereIn('clip_id', $chunk)->get(['clip_id', 'rating', 'reason']) as $r) {
                    $ratings[$kind.':'.$r->clip_id] = [(string) $r->rating, (string) $r->reason];
                }
            }
        }
    }

    $empty = fn () => [
        'voices' => 0, 'finished' => 0, 'members' => [],
        'remade_within_10_min' => ['same_settings' => 0, 'other_settings' => 0],
        'rated' => 0, 'thumbs_up' => 0, 'thumbs_down' => 0, 'down_mispronounced' => 0, 'down_other_reasons' => 0,
        'translated' => 0, 'by_api' => 0,
    ];
    $add = function (array &$g, array $v) use ($ratings): void {
        $g['voices']++;
        $g['members'][$v['uid']] = true;
        if ($v['done']) {
            $g['finished']++;
        }
        if (! empty($v['remade'])) {
            $g['remade_within_10_min'][$v['remade']]++;
        }
        if ($v['translate']) {
            $g['translated']++;
        }
        if ($v['api']) {
            $g['by_api']++;
        }
        $r = $ratings[$v['kind'].':'.$v['id']] ?? null;
        if ($r && in_array($r[0], ['up', 'down'], true)) {
            $g['rated']++;
            $g[$r[0] === 'up' ? 'thumbs_up' : 'thumbs_down']++;
            if ($r[0] === 'down') {
                $g[$r[1] === 'mispronounced' ? 'down_mispronounced' : 'down_other_reasons']++;
            }
        }
    };

    // Groups: the word was there and would change the text, and the voice was made while the feature
    // was on (by the setting's last change) / off; applied (seen in what the voice read) / not seen.
    $groups = [
        'word_in_text_applied_seen' => $empty(),
        'word_in_text_would_change_not_applied' => $empty(),
        'word_in_text_already_written_their_way' => $empty(),
        'word_saved_only_after_the_voice' => $empty(),
        'word_only_with_a_joined_letter_not_matched' => $empty(),
        'no_word_in_text' => $empty(),
    ];
    $byKind = ['audio' => $empty(), 'demo' => $empty()];
    $byTime = [];
    foreach ($voices as $v) {
        $key = match (true) {
            $v['group'] === 'no_word' => 'no_word_in_text',
            $v['group'] === 'word_saved_later' => 'word_saved_only_after_the_voice',
            $v['group'] === 'only_with_a_joined_letter' => 'word_only_with_a_joined_letter_not_matched',
            ! $v['changes'] => 'word_in_text_already_written_their_way',
            $v['applied'] === true => 'word_in_text_applied_seen',
            default => 'word_in_text_would_change_not_applied',
        };
        $add($groups[$key], $v);
        if ($v['group'] === 'word') {
            $add($byKind[$v['kind']], $v);
            $when = $offSince && $v['at']->gte($offSince) ? 'after_switch_off' : ($onSince && $v['at']->lt($onSince) ? 'before_switch_on' : 'before_last_change');
            $byTime[$when] ??= $empty();
            $add($byTime[$when], $v);
        }
    }
    $finish = function (array $g): array {
        $g['members'] = count($g['members']);
        $g['remade_share_of_finished'] = $g['finished'] ? round(array_sum($g['remade_within_10_min']) / $g['finished'], 3) : null;
        $g['thumbs_down_share_of_rated'] = $g['rated'] ? round($g['thumbs_down'] / $g['rated'], 3) : null;

        return $g;
    };

    // Members by payment among those whose voices held a word.
    $pay = [];
    foreach (array_unique(array_map(fn ($v) => $v['uid'], array_filter($voices, fn ($v) => $v['group'] === 'word'))) as $uid) {
        $k = $payKind((int) $uid);
        $pay[$k] = ($pay[$k] ?? 0) + 1;
    }

    return [
        'groups' => array_map($finish, $groups),
        'voices_with_a_word_by_where' => array_map($finish, $byKind),
        'voices_with_a_word_by_setting_time' => array_map($finish, $byTime),
        'members_whose_voices_held_a_word_by_payment' => $pay,
        'members_with_words_who_made_any_voice' => count($byUser),
        'ratings_first_rated_at' => $ratingsSince ? (string) $ratingsSince : null,
        'setting_last_change_at' => ($offSince ?? $onSince)?->toIso8601String(),
        'note' => 'A word counts only if saved before the voice. "applied_seen": what the voice read (kept only when it differs from the text) holds the spoken form. Remade: the same member made the same text again (finished) within 10 minutes. Ratings exist only since ratings_first_rated_at. "word_only_with_a_joined_letter_not_matched": the text holds a saved Arabic word only with ال، و، ب، ل، ف or ك joined in front, which the whole-word match leaves as written.',
    ];
});

// A baseline: of all members (not admins) who made a studio voice in the window, how many pay.
$section('baseline', function () use ($since, $has, $payKind, $excluded) {
    $ids = DB::table('audio_generations')->where('created_at', '>=', $since)->distinct()->pluck('user_id')->map(fn ($v) => (int) $v)->all();
    $pay = ['paying_card' => 0, 'trial' => 0, 'paid_plan_other_payment' => 0, 'free' => 0];
    $n = 0;
    foreach ($ids as $id) {
        if (isset($excluded[$id])) {
            continue;
        }
        $n++;
        $pay[$payKind($id)]++;
    }
    $o = ['members_who_made_a_studio_voice' => $n, 'by_payment' => $pay];
    if ($has('voice_ratings')) {
        $o['all_ratings_in_window'] = [
            'up' => DB::table('voice_ratings')->where('rated_at', '>=', $since)->where('rating', 'up')->count(),
            'down' => DB::table('voice_ratings')->where('rated_at', '>=', $since)->where('rating', 'down')->count(),
            'down_mispronounced' => DB::table('voice_ratings')->where('rated_at', '>=', $since)->where('rating', 'down')->where('reason', 'mispronounced')->count(),
        ];
    }

    return $o;
});

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";

<?php

/*
 * For the "Server deploy" workflow's release-errors mode, on either site: the
 * errors in the app's logs since the last deploy, beside the same length of time
 * and the whole day before it, so a new kind stands out; and the saved texts
 * (Site Settings, plans, unsent newsletters) that still speak of the free demo
 * page. Prints the kind of error and its line of code, and the names of the
 * settings: never a message, a member, or a saved text. READ ONLY database
 * session; writes nothing.
 *
 *   ssh user@host 'cd ~/public_html && php' < scripts/support/release_errors.php
 */
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (in_array(Illuminate\Support\Facades\DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
    Illuminate\Support\Facades\DB::statement('SET SESSION TRANSACTION READ ONLY');
}

// The list of deployed files is written by a deploy only; the manifest beside it by every run of the workflow.
$deployed = @filemtime('storage/app/listen-deploy/deployed-files.txt');
if (! $deployed) {
    exit("No deploy found on this server.\n");
}
$length = max(60, time() - $deployed);
$at = fn (int $time): string => date('Y-m-d H:i:s', $time);
echo 'Last deploy: ', gmdate('Y-m-d H:i', $deployed), ' UTC, ', (int) round($length / 60), " minutes ago\n";

echo "== Errors in the app's logs: since the deploy | as long before it | the day before it ==\n";
$from = $at($deployed - 86400);
$root = rtrim((string) realpath('.'), '/').'/';
$kinds = [];
$read = [];
foreach (glob('storage/logs/*.log') ?: [] as $file) {
    if (filemtime($file) < $deployed - 86400) {
        continue;
    }
    $read[basename($file)] = ['lines' => 0, 'entries' => 0, 'errors' => 0, 'newest' => 'never', 'levels' => [], 'last' => gmdate('Y-m-d H:i', filemtime($file))];
    $handle = fopen($file, 'r');
    while ($handle && ($line = fgets($handle)) !== false) {
        $read[basename($file)]['lines']++;
        // Every entry counted by its level, whatever its date: shows that errors are recognised when there are any.
        if (preg_match('/^\[(\d{4}-\d\d-\d\d)[ T](\d\d:\d\d)[^\]]*\] \w+\.([A-Z]+): /', $line, $entry)) {
            $read[basename($file)]['entries']++;
            $read[basename($file)]['levels'][$entry[3]] = ($read[basename($file)]['levels'][$entry[3]] ?? 0) + 1;
            if (in_array($entry[3], ['ERROR', 'CRITICAL', 'ALERT', 'EMERGENCY'], true)) {
                $read[basename($file)]['errors']++;
                $read[basename($file)]['newest'] = $entry[1].' '.$entry[2];
            }
        }
        if (! preg_match('/^\[(\d{4}-\d\d-\d\d)[ T](\d\d:\d\d:\d\d)[^\]]*\] \w+\.(ERROR|CRITICAL|ALERT|EMERGENCY): /', $line, $m) || ($when = $m[1].' '.$m[2]) < $from) {
            continue;
        }
        if (preg_match('/\[object\] \(([\w\\\\]+)\(code/', $line, $class)) {
            preg_match('/ at (\/[^\s"]+?):(\d+)\)/', $line, $place);
            $kind = $class[1].(isset($place[1]) ? ' at '.str_replace($root, '', $place[1]).':'.$place[2] : '');
        } else {
            // A line written by the app itself: its first few plain words only.
            preg_match('/^[A-Za-z][A-Za-z \-]{2,59}/', substr($line, strlen($m[0])), $words);
            $kind = 'said by the app: '.trim($words[0] ?? '(no plain words)');
        }
        $kinds[$kind] ??= [0, 0, 0];
        if ($when >= $at($deployed)) {
            $kinds[$kind][0]++;
        } else {
            $kinds[$kind][2]++;
            $kinds[$kind][1] += $when >= $at($deployed - $length) ? 1 : 0;
        }
    }
    if ($handle) {
        fclose($handle);
    }
}
uasort($kinds, fn (array $a, array $b): int => [$b[0], $b[2]] <=> [$a[0], $a[2]]);
foreach (array_slice($kinds, 0, 40, true) as $kind => [$since, $same, $day]) {
    printf("  %5d | %5d | %5d  %s%s\n", $since, $same, $day, $kind, $since > 0 && $day === 0 ? '   <- new since the deploy' : '');
}
echo $kinds === [] ? "  none\n" : sprintf("  in all: %d | %d | %d\n", ...array_map(fn (int $i): int => array_sum(array_column($kinds, $i)), [0, 1, 2]));

echo "== Log files read (log level: ", (string) config('logging.channels.'.config('logging.default').'.level', 'not set'), ", time zone: ", date_default_timezone_get(), ") ==\n";
foreach ($read as $name => $about) {
    printf("  %s: %d lines, %d entries, last written %s UTC; errors in the whole file: %d, the newest %s; by level: %s\n", $name, $about['lines'], $about['entries'], $about['last'], $about['errors'], $about['newest'], http_build_query($about['levels'], '', ', '));
}
echo $read === [] ? "  none: this check saw no log at all\n" : '';

echo "== Saved texts that speak of the demo ==\n";
$speaks = fn (?string $text): int => preg_match_all('~/demo\b|\bdemo\b(?!_)|ديمو~iu', (string) $text) ?: 0;
$found = 0;
foreach (App\Models\SiteSetting::query()->orderBy('key')->get(['key', 'value']) as $setting) {
    if (($n = $speaks(is_string($setting->value) ? $setting->value : json_encode($setting->value, JSON_UNESCAPED_UNICODE))) > 0) {
        $found++;
        echo '  Site Settings, ', $setting->key, ": {$n}\n";
    }
}
foreach (App\Models\Plan::query()->orderBy('id')->get() as $plan) {
    if (($n = $speaks(json_encode($plan->getAttributes(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))) > 0) {
        $found++;
        echo '  plan ', $plan->slug, ": {$n}\n";
    }
}
foreach (App\Models\Newsletter::query()->orderBy('id')->get() as $letter) {
    if (($n = $speaks(json_encode($letter->getAttributes(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))) > 0) {
        $found++;
        echo '  newsletter #', $letter->id, ' (', (string) $letter->status, "): {$n}\n";
    }
}
echo $found === 0 ? "  none\n" : '';

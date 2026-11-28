<?php

/*
 * One-off, read-only: has outside mail stopped reaching the Titan help mailbox since the
 * domain's MX records gained smtp.google.com (priority 1, created 9 Nov 2026)? Opens the
 * mailbox with EXAMINE (read-only: nothing is marked read, moved or deleted) and prints
 * only how many messages arrived each day, and how many of those came from outside
 * listenai.studio. No sender, subject or content is printed.
 */
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\TitanMailbox;

echo 'Now (UTC): ', now()->utc()->toDateTimeString(), "\n";
$user = TitanMailbox::username();
echo 'mailbox: help@ (', $user === 'help@listenai.studio' ? 'as expected' : 'a different address', ")\n";
try {
    $password = TitanMailbox::requirePassword();
} catch (Throwable $e) {
    echo "no mailbox password saved; stopping\n";
    exit(0);
}

$fp = @stream_socket_client('ssl://imap.titan.email:993', $errno, $errstr, 20);
if (! $fp) {
    echo "could not reach imap.titan.email:993 ($errno)\n";
    exit(0);
}
stream_set_timeout($fp, 30);
$n = 0;
$cmd = function (string $line) use ($fp, &$n): array {
    $tag = 'a'.(++$n);
    fwrite($fp, $tag.' '.$line."\r\n");
    $out = [];
    while (($l = fgets($fp)) !== false) {
        $out[] = rtrim($l, "\r\n");
        if (str_starts_with($l, $tag.' ')) {
            break;
        }
    }

    return $out;
};
fgets($fp);
$quote = fn (string $s) => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $s).'"';
$login = $cmd('LOGIN '.$quote($user).' '.$quote($password));
if (! str_contains((string) end($login), 'OK')) {
    echo "login refused\n";
    exit(0);
}
echo "signed in (read-only from here)\n";

foreach ($cmd('LIST "" "*"') as $l) {
    if (preg_match('/^\* LIST \(([^)]*)\) "[^"]*" (.+)$/', $l, $m)) {
        $folder = trim($m[2], '"');
        $status = implode(' ', $cmd('STATUS '.$quote($folder).' (MESSAGES)'));
        preg_match('/MESSAGES (\d+)/', $status, $c);
        echo '  folder ', $folder, ': ', $c[1] ?? '?', " messages\n";
    }
}

foreach (['INBOX', 'Spam', 'Junk'] as $folder) {
    $ex = $cmd('EXAMINE '.$quote($folder));
    if (! str_contains((string) end($ex), 'OK')) {
        continue;
    }
    $ids = [];
    foreach ($cmd('SEARCH SINCE 15-Oct-2026') as $l) {
        if (str_starts_with($l, '* SEARCH')) {
            $ids = array_filter(explode(' ', trim(substr($l, 8))));
        }
    }
    echo "== $folder: arrived since 15 Oct 2026: ", count($ids), " ==\n";
    if (! $ids) {
        continue;
    }
    $days = [];
    $current = null;
    foreach ($cmd('FETCH '.implode(',', $ids).' (INTERNALDATE BODY.PEEK[HEADER.FIELDS (FROM)])') as $l) {
        if (preg_match('/INTERNALDATE "([^"]+)"/', $l, $m)) {
            $current = date('Y-m-d', strtotime($m[1]));
            $days[$current] ??= ['all' => 0, 'outside' => 0];
            $days[$current]['all']++;
        }
        if ($current && preg_match('/^From:.*@([A-Za-z0-9.-]+)/i', $l, $m)) {
            if (strtolower($m[1]) !== 'listenai.studio') {
                $days[$current]['outside']++;
            }
            $current = null;
        }
    }
    ksort($days);
    foreach ($days as $day => $c) {
        echo '  ', $day, ': ', $c['all'], ' (from outside: ', $c['outside'], ")\n";
    }
}
$cmd('LOGOUT');
fclose($fp);

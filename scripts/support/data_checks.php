<?php
// One-off, read-only: which page titles and descriptions are overridden in the admin on live.
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
DB::statement('SET SESSION TRANSACTION READ ONLY');
$rows = DB::table('site_settings')->where('key', 'like', 'seo\_%')->where(fn ($q) => $q->where('key', 'like', '%title%')->orWhere('key', 'like', '%description%'))->orderBy('key')->get(['key', 'value', 'updated_at']);
echo "== seo title/description settings stored on live: ".$rows->count()." ==\n";
foreach ($rows as $r) echo "  {$r->key} (".mb_strlen((string) $r->value)." chars, {$r->updated_at}): ".mb_substr(str_replace("\n", ' ', (string) $r->value), 0, 110)."\n";
echo "\n== footer social links set ==\n";
foreach (DB::table('site_settings')->where('key', 'like', 'footer_social_%_url')->get(['key', 'value']) as $r) echo "  {$r->key}: ".((string) $r->value === '' ? '(empty)' : $r->value)."\n";

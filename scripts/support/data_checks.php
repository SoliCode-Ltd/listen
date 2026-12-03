<?php
// One-off, read-only: the plans as they are on sale (no member data), and member 11298's credit use.
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
DB::statement('SET SESSION TRANSACTION READ ONLY');
$cols = array_values(array_intersect(Schema::getColumnListing('plans'), ['id', 'slug', 'name', 'kind', 'price_cents', 'yearly_price_cents', 'is_active', 'monthly_chars', 'commercial_use_allowed', 'api_access_enabled', 'pack_valid_days', 'valid_days', 'pack_days', 'sort_order']));
echo "== plans ==\n";
foreach (DB::table('plans')->orderBy('price_cents')->get($cols) as $p) echo '  '.json_encode((array) $p)."\n";
echo "\n== member 11298 credits this period ==\n";
foreach (DB::table('usage_counters')->where('user_id', 11298)->get() as $r) echo '  '.json_encode((array) $r)."\n";
echo "  generations by hour: ".json_encode(DB::table('audio_generations')->where('user_id', 11298)->selectRaw("date_format(created_at, '%m-%d %H:00') h, count(*) c")->groupBy('h')->pluck('c', 'h'))."\n";
$gcols = Schema::getColumnListing('audio_generations');
foreach (['source', 'channel', 'via', 'language', 'dialect', 'is_api'] as $c) if (in_array($c, $gcols)) echo "  by {$c}: ".json_encode(DB::table('audio_generations')->where('user_id', 11298)->selectRaw("{$c} v, count(*) c")->groupBy('v')->pluck('c', 'v'))."\n";
foreach (['characters', 'chars', 'char_count', 'text_length', 'credits'] as $c) if (in_array($c, $gcols)) echo "  sum {$c}: ".DB::table('audio_generations')->where('user_id', 11298)->sum($c)."\n";

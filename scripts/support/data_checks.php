<?php

/*
 * One-off, read-only: the voice samples the site plays for Saudi Arabic (single voices whose
 * dialect is ar-SA*, and dialogues with a Saudi speaker), with their public audio links, for the
 * Saudi companies email. No member data. Writes nothing.
 */
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\VoiceSample;
use Illuminate\Support\Facades\DB;

if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
    DB::statement('SET SESSION TRANSACTION READ ONLY');
}
$base = rtrim((string) config('app.url'), '/');
echo 'Now (UTC): ', now()->utc()->toDateTimeString(), "\n";
$rows = VoiceSample::query()->active()->orderByDesc('is_featured')->ordered()->get();
echo 'active samples: ', $rows->count(), "\n== Saudi ==\n";
foreach ($rows as $s) {
    $speakers = (array) data_get($s->metadata, 'speakers', []);
    $saudiSpeaker = collect($speakers)->contains(fn ($sp) => str_starts_with(strtoupper((string) ($sp['dialect'] ?? '')), 'AR-SA'));
    if (! str_starts_with(strtoupper((string) $s->dialect), 'AR-SA') && ! $saudiSpeaker) {
        continue;
    }
    $url = (string) $s->audio_url;
    $abs = str_starts_with($url, 'http') ? $url : $base.$url;
    $file = $s->audio_path ? (Illuminate\Support\Facades\Storage::disk('public')->exists($s->audio_path) ? 'file ok' : 'FILE MISSING') : 'no path';
    echo json_encode([
        'id' => $s->id, 'cat' => $s->category, 'dialect' => $s->dialect, 'lang' => $s->language, 'provider' => $s->provider,
        'emotion' => $s->emotion, 'gender' => $s->gender, 'voice' => $s->voice_name, 'featured' => $s->is_featured,
        'hero' => $s->show_in_hero, 'showcase' => $s->show_in_showcase, 'secs' => $s->duration_seconds,
        'title' => $s->title, 'title_ar' => $s->title_ar, 'desc_ar' => mb_substr((string) $s->description_ar, 0, 80),
        'text_ar' => mb_substr((string) ($s->sample_text_ar ?: $s->sample_text), 0, 110),
        'speakers' => array_map(fn ($sp) => ($sp['dialect'] ?? '').'/'.($sp['gender'] ?? ''), $speakers),
        'url' => $abs, 'file' => $file,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
}
echo "== categories ==\n", json_encode($rows->countBy('category')), "\n";

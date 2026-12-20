<?php

use App\Support\Pronunciations;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Members' pronunciations, matched exactly (App\Support\Pronunciations):
 * - with_prefixes: the word is also found with و ف ب ل ك or ال joined to its front
 *   («ومحمد»), only when the member ticks it (off for every existing word);
 * - word_key keeps ى/ي, ة/ه and the hamza forms apart, and the case of «US» or
 *   «IT», so «على» and «علي» are two words. On MySQL/MariaDB the column compares
 *   byte for byte (utf8mb4_bin), or its unique index would still fold them.
 * Every key is worked out again; where two of a member's words now have the same
 * key, the newer is kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('pronunciations', 'with_prefixes')) {
            Schema::table('pronunciations', function (Blueprint $table) {
                $table->boolean('with_prefixes')->default(false)->after('spoken');
            });
        }

        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE pronunciations MODIFY word_key VARCHAR(60) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL');
        }

        $rows = DB::table('pronunciations')->orderBy('id')->get(['id', 'user_id', 'word', 'updated_at']);
        if ($rows->isEmpty()) {
            return;
        }
        // The newest of each member's words with one key.
        $keep = [];
        foreach ($rows as $row) {
            $key = Pronunciations::key((string) $row->word);
            $slot = $row->user_id.'|'.$key;
            $newer = ! isset($keep[$slot])
                || [(string) $row->updated_at, (int) $row->id] >= [(string) $keep[$slot]['updated_at'], (int) $keep[$slot]['id']];
            if ($newer) {
                $keep[$slot] = ['id' => (int) $row->id, 'updated_at' => $row->updated_at, 'key' => $key];
            }
        }
        $kept = array_column($keep, 'key', 'id');

        DB::transaction(function () use ($rows, $kept): void {
            $older = $rows->pluck('id')->map(fn ($id): int => (int) $id)->reject(fn (int $id): bool => isset($kept[$id]))->values();
            if ($older->isNotEmpty()) {
                DB::table('pronunciations')->whereIn('id', $older->all())->delete();
            }
            // A key no row can have first, so no two rows share one on the way.
            foreach (array_keys($kept) as $id) {
                DB::table('pronunciations')->where('id', $id)->update(['word_key' => '~'.$id]);
            }
            foreach ($kept as $id => $key) {
                DB::table('pronunciations')->where('id', $id)->update(['word_key' => $key]);
            }
        });
    }

    public function down(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE pronunciations MODIFY word_key VARCHAR(60) NOT NULL');
        }
        if (Schema::hasColumn('pronunciations', 'with_prefixes')) {
            Schema::table('pronunciations', function (Blueprint $table) {
                $table->dropColumn('with_prefixes');
            });
        }
    }
};

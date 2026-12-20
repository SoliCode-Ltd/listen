<?php

namespace App\Http\Controllers;

use App\Models\Pronunciation;
use App\Models\User;
use App\Rules\DoesNotContainProfanity;
use App\Services\ProfanityFilter;
use App\Support\Pronunciations;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The studio's pronunciation panel: a member saves, changes and deletes their
 * own words (App\Support\Pronunciations). Every answer is the member's whole
 * list, newest first, as the panel shows it.
 */
class PronunciationController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $userId = (int) $request->user()->id;
        // Switched off in the admin (or not for this member): a page left open can't save either.
        abort_unless(Pronunciations::allowsMember($userId), 404);

        // Invisible characters pasted from a document never make two words of one.
        foreach (['word', 'spoken'] as $field) {
            if (is_string($request->input($field))) {
                $request->merge([$field => Pronunciations::clean((string) $request->input($field))]);
            }
        }
        // What the voice will say is read by the same word list as the studio's text.
        $words = new DoesNotContainProfanity(app(ProfanityFilter::class), 'ui.dashboard.pron.error_prohibited');
        $data = $request->validate([
            'id' => ['nullable', 'integer'],
            // Undo of a delete a moment ago: the same row comes back, in its place on the list.
            'restore' => ['nullable', 'integer'],
            'word' => ['bail', 'required', 'string', 'max:'.Pronunciations::WORD_MAX, $words],
            'spoken' => ['bail', 'required', 'string', 'max:'.Pronunciations::SPOKEN_MAX, $words],
            'with_prefixes' => ['nullable', 'boolean'],
        ], [
            'word.required' => __('ui.dashboard.pron.error_empty'),
            'spoken.required' => __('ui.dashboard.pron.error_empty'),
            'word.max' => __('ui.dashboard.pron.error_long_word'),
            'spoken.max' => __('ui.dashboard.pron.error_long_spoken'),
        ]);
        $word = (string) $data['word'];
        $spoken = (string) $data['spoken'];

        // Each error under the field that caused it.
        $error = match (true) {
            preg_match('/[<>\[\]]/u', $word) === 1 => ['word', 'error_tags'],
            preg_match('/\p{L}/u', $word) !== 1 => ['word', 'error_word'],
            Pronunciations::tokenCount($word) > Pronunciations::WORD_TOKENS => ['word', 'error_words'],
            ! Pronunciations::isWord($word) => ['word', 'error_word'],
            preg_match('/[<>\[\]]/u', $spoken) === 1 => ['spoken', 'error_tags'],
            preg_match('/\p{L}/u', $spoken) !== 1 => ['spoken', 'error_spoken'],
            Pronunciations::tokenCount($spoken) > Pronunciations::SPOKEN_TOKENS => ['spoken', 'error_spoken_words'],
            $word === $spoken => ['spoken', 'error_same'],
            default => null,
        };
        if ($error !== null) {
            throw ValidationException::withMessages([$error[0] => __('ui.dashboard.pron.'.$error[1])]);
        }

        // Joined letters only where they can work (an Arabic word and spelling); off otherwise.
        $joined = (bool) ($data['with_prefixes'] ?? false) && Pronunciations::prefixesAllowed($word, $spoken);
        // Nor may the spelling with a letter joined to its front be a refused word («ك» + «س»).
        // (What the voice reads is read by the word list again before it is said.)
        if ($joined) {
            $filter = app(ProfanityFilter::class);
            foreach (Pronunciations::JOINED_FRONTS as $front) {
                if ($filter->firstMatch($front.$spoken) !== null) {
                    throw ValidationException::withMessages(['spoken' => __('ui.dashboard.pron.error_prohibited')]);
                }
            }
        }

        $fields = [
            'word' => $word,
            'word_key' => Pronunciations::key($word),
            'spoken' => $spoken,
            'with_prefixes' => $joined,
        ];
        $editingId = isset($data['id']) ? (int) $data['id'] : null;
        $restoreId = isset($data['restore']) ? (int) $data['restore'] : null;

        try {
            $this->keep($userId, $editingId, $fields, $restoreId);
        } catch (UniqueConstraintViolationException) {
            // The same word saved twice at once (a double click, two tabs): the other save is in
            // now, so this one finds it and gives it this pronunciation.
            try {
                $this->keep($userId, $editingId, $fields);
            } catch (UniqueConstraintViolationException) {
                // Saved by the other request all the same: the list below shows it.
            }
        }

        return response()->json(['items' => Pronunciations::panelItems($userId)]);
    }

    public function destroy(Request $request, int $pronunciation): JsonResponse
    {
        $userId = (int) $request->user()->id;
        abort_unless(Pronunciations::allowsMember($userId), 404);
        if (Pronunciation::query()->where('user_id', $userId)->whereKey($pronunciation)->delete() > 0) {
            // The panel's Undo may bring this very row back for a few minutes.
            Cache::put(self::undoKey($userId, $pronunciation), true, now()->addMinutes(5));
        }

        return response()->json(['items' => Pronunciations::panelItems($userId)]);
    }

    /**
     * One member's saves one at a time (their row is locked), so the limit and the
     * one-row-per-word rule hold with two saves at once.
     *
     * @param  array{word: string, word_key: string, spoken: string, with_prefixes: bool}  $fields
     * @param  int|null  $restoreId  a row this member deleted a moment ago, brought back with its own id (Undo)
     */
    private function keep(int $userId, ?int $editingId, array $fields, ?int $restoreId = null): void
    {
        DB::transaction(function () use ($userId, $editingId, $fields, $restoreId): void {
            User::query()->whereKey($userId)->lockForUpdate()->first(['id']);

            $editing = $editingId !== null ? Pronunciation::query()->where('user_id', $userId)->find($editingId) : null;
            $sameWord = Pronunciation::query()->where('user_id', $userId)->where('word_key', $fields['word_key'])->first();
            if ($editing && $sameWord && $sameWord->id !== $editing->id) {
                // Changed into a word already on the list: that one takes the new pronunciation.
                $editing->delete();
                $editing = $sameWord;
            }
            $entry = $editing ?? $sameWord;
            if (! $entry && Pronunciation::query()->where('user_id', $userId)->count() >= Pronunciations::LIMIT) {
                throw ValidationException::withMessages(['word' => __('ui.dashboard.pron.error_full')]);
            }

            $row = $entry ?? new Pronunciation(['user_id' => $userId]);
            // The list is newest first: the word deleted a moment ago returns to its own place.
            if (! $entry && $restoreId !== null && Cache::pull(self::undoKey($userId, $restoreId)) === true
                && ! Pronunciation::query()->whereKey($restoreId)->exists()) {
                $row->setAttribute('id', $restoreId);
            }
            $row->fill($fields)->save();
        });
    }

    private static function undoKey(int $userId, int $id): string
    {
        return 'pron-undo:'.$userId.':'.$id;
    }
}

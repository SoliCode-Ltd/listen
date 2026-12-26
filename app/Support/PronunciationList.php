<?php

namespace App\Support;

use App\Models\Pronunciation;
use App\Models\User;
use App\Rules\DoesNotContainProfanity;
use App\Services\ProfanityFilter;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * A member's own list of saved pronunciations: saving a word and deleting one, the same way
 * wherever it is asked (the studio's panel, the developer API, the MCP server), with the same
 * checks, the same limit and one row for each word. What a saved word does to a text is in
 * App\Support\Pronunciations.
 */
final class PronunciationList
{
    /**
     * Saves a word: a new one, the one being changed ("id"), or the entry the list already has
     * for the same word, which takes the new pronunciation.
     *
     * @param  array<string, mixed>  $input  word, spoken, with_prefixes; from the panel also id (the
     *                                       entry being changed) and restore (the entry deleted a moment ago, for Undo)
     *
     * @throws ValidationException each error under the field that caused it (PronunciationListFull when the list is full)
     */
    public static function save(int $userId, array $input): Pronunciation
    {
        // Invisible characters pasted from a document never make two words of one.
        foreach (['word', 'spoken'] as $field) {
            if (is_string($input[$field] ?? null)) {
                $input[$field] = Pronunciations::clean((string) $input[$field]);
            }
        }
        // What the voice will say is read by the same word list as the studio's text.
        $words = new DoesNotContainProfanity(app(ProfanityFilter::class), 'ui.dashboard.pron.error_prohibited');
        $data = Validator::make($input, [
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
        ])->validate();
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
            return self::keep($userId, $editingId, $fields, $restoreId);
        } catch (UniqueConstraintViolationException) {
            // The same word saved twice at once (a double click, two tabs): the other save is in
            // now, so this one finds it and gives it this pronunciation.
            try {
                return self::keep($userId, $editingId, $fields);
            } catch (UniqueConstraintViolationException) {
                // Saved by the other request all the same: that is the entry.
                return Pronunciation::query()->where('user_id', $userId)->where('word_key', $fields['word_key'])->firstOrFail();
            }
        }
    }

    /**
     * Deletes one of the member's own words, for good. False when the list has no such entry.
     * (The panel's Undo may bring this very row back for a few minutes: save() with "restore".)
     */
    public static function delete(int $userId, int $id): bool
    {
        if (Pronunciation::query()->where('user_id', $userId)->whereKey($id)->delete() < 1) {
            return false;
        }
        Cache::put(self::undoKey($userId, $id), true, now()->addMinutes(5));

        return true;
    }

    /**
     * One member's saves one at a time (their row is locked), so the limit and the
     * one-row-per-word rule hold with two saves at once.
     *
     * @param  array{word: string, word_key: string, spoken: string, with_prefixes: bool}  $fields
     * @param  int|null  $restoreId  a row this member deleted a moment ago, brought back with its own id (Undo)
     */
    private static function keep(int $userId, ?int $editingId, array $fields, ?int $restoreId = null): Pronunciation
    {
        return DB::transaction(function () use ($userId, $editingId, $fields, $restoreId): Pronunciation {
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
                throw PronunciationListFull::withMessages(['word' => __('ui.dashboard.pron.error_full')]);
            }

            $row = $entry ?? new Pronunciation(['user_id' => $userId]);
            // The list is newest first: the word deleted a moment ago returns to its own place.
            if (! $entry && $restoreId !== null && Cache::pull(self::undoKey($userId, $restoreId)) === true
                && ! Pronunciation::query()->whereKey($restoreId)->exists()) {
                $row->setAttribute('id', $restoreId);
            }
            $row->fill($fields)->save();

            return $row;
        });
    }

    private static function undoKey(int $userId, int $id): string
    {
        return 'pron-undo:'.$userId.':'.$id;
    }
}

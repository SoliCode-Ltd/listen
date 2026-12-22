<?php

namespace App\Http\Controllers;

use App\Support\PronunciationList;
use App\Support\Pronunciations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The studio's pronunciation panel: a member saves, changes and deletes their
 * own words (App\Support\PronunciationList, which the developer API uses too).
 * Every answer is the member's whole list, newest first, as the panel shows it.
 */
class PronunciationController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $userId = (int) $request->user()->id;
        // Switched off in the admin (or not for this member): a page left open can't save either.
        abort_unless(Pronunciations::allowsMember($userId), 404);

        PronunciationList::save($userId, $request->only(['id', 'restore', 'word', 'spoken', 'with_prefixes']));

        return response()->json(['items' => Pronunciations::panelItems($userId)]);
    }

    public function destroy(Request $request, int $pronunciation): JsonResponse
    {
        $userId = (int) $request->user()->id;
        abort_unless(Pronunciations::allowsMember($userId), 404);
        PronunciationList::delete($userId, $pronunciation);

        return response()->json(['items' => Pronunciations::panelItems($userId)]);
    }
}

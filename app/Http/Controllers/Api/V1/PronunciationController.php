<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ApiKey;
use App\Support\Api\ApiError;
use App\Support\Api\ApiPresenter;
use App\Support\PronunciationList;
use App\Support\PronunciationListFull;
use App\Support\Pronunciations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET|POST /v1/pronunciations, DELETE /v1/pronunciations/{id}
 *
 * The member's own saved pronunciations (the studio's «النطق» button): how a word is said in
 * every new voice they make, wherever it is made. The same list, checks and limit as the
 * studio's panel (App\Support\PronunciationList). Only where the admin has switched the
 * feature on for this member.
 */
class PronunciationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $rows = Pronunciations::forUser($this->memberId($request));

        return response()->json([
            'pronunciations' => $rows->map(fn ($row): array => ApiPresenter::pronunciation($row))->values()->all(),
            'count' => $rows->count(),
            'limit' => Pronunciations::LIMIT,
        ]);
    }

    /** Saves a word: a new one, or the new pronunciation of a word already on the list. */
    public function store(Request $request): JsonResponse
    {
        $userId = $this->memberId($request);
        $joined = $request->input('joined_letters');
        if ($joined !== null && ! is_bool($joined)) {
            throw ApiError::invalid('validation_failed', 'joined_letters must be true or false.', 'joined_letters');
        }

        try {
            $row = PronunciationList::save($userId, [
                'word' => $request->input('word'),
                'spoken' => $request->input('spoken'),
                'with_prefixes' => $joined === true,
            ]);
        } catch (PronunciationListFull) {
            throw ApiError::invalid('pronunciation_limit_reached',
                'This account has saved the most words it can keep ('.Pronunciations::LIMIT.'). Delete one to add another.', 'word', 409);
        }

        return response()->json(ApiPresenter::pronunciation($row) + ['created' => $row->wasRecentlyCreated], $row->wasRecentlyCreated ? 201 : 200);
    }

    public function destroy(Request $request, string $pronunciationId): JsonResponse
    {
        $userId = $this->memberId($request);
        // The page where a member allows an app with "Sign in with Listen" promises it cannot
        // delete anything (lang connect.cannot): by whatever way such an app asks.
        $apiKey = $request->attributes->get('api_key');
        if ($apiKey instanceof ApiKey && $apiKey->isConnectedApp()) {
            throw new ApiError(403, ApiError::TYPE_PERMISSION, 'delete_not_allowed',
                'An app connected with "Sign in with Listen" cannot delete anything. Delete the word in the Listen studio.');
        }
        if (! ctype_digit($pronunciationId) || ! PronunciationList::delete($userId, (int) $pronunciationId)) {
            throw ApiError::notFound('pronunciation', 'pronunciation_id');
        }

        return response()->json(['pronunciation_id' => (int) $pronunciationId, 'deleted' => true]);
    }

    /** The member, when saved pronunciations are switched on for them (Admin → TTS Settings). */
    private function memberId(Request $request): int
    {
        $userId = (int) $request->user()->id;
        if (! Pronunciations::allowsMember($userId)) {
            throw new ApiError(403, ApiError::TYPE_PERMISSION, 'pronunciations_not_available',
                'Saved pronunciations are not available on this account yet.');
        }

        return $userId;
    }
}

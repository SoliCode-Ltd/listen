<?php

namespace App\Http\Controllers;

use App\Models\VoiceRating;
use App\Services\Ratings\VoiceRatings;
use DomainException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * "Did this sound right?": a member's tap on a voice they made, in the studio or the free demo
 * (App\Services\Ratings\VoiceRatings). The note is never logged.
 */
class VoiceRatingController extends Controller
{
    public function store(Request $request, VoiceRatings $ratings): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in([VoiceRating::KIND_AUDIO, VoiceRating::KIND_DEMO])],
            'id' => ['required', 'integer', 'min:1'],
            'value' => ['nullable', Rule::in([VoiceRating::UP, VoiceRating::DOWN])],
            'reason' => ['nullable', Rule::in(VoiceRating::REASONS)],
            'note' => ['nullable', 'string', 'max:200'],
            'seq' => ['nullable', 'integer', 'min:0', 'max:1000000'],
        ]);

        try {
            $rating = $ratings->rate(
                $request->user(),
                (string) $data['kind'],
                (int) $data['id'],
                $data['value'] ?? null,
                ($data['value'] ?? null) === VoiceRating::DOWN ? ($data['reason'] ?? null) : null,
                ($data['value'] ?? null) === VoiceRating::DOWN ? ($data['note'] ?? null) : null,
                (int) ($data['seq'] ?? 0),
            );
        } catch (ModelNotFoundException) {
            return response()->json(['ok' => false, 'message' => __('ui.rating.save_failed')], 404);
        } catch (DomainException) {
            return response()->json(['ok' => false, 'message' => __('ui.rating.save_failed')], 409);
        }

        return response()->json(['ok' => true, 'rating' => $rating->forPage()]);
    }
}

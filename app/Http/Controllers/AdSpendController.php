<?php

namespace App\Http\Controllers;

use App\Support\Billing\AdSpendFeed;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /api/ad-spend: the advertising cost of each day, sent by the script inside the
 * Google Ads account (App\Support\Billing\AdSpendFeed). Only a request carrying
 * the site's secret is taken; it can add or correct advertising spending and
 * nothing else.
 */
class AdSpendController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        if (! AdSpendFeed::accepts($request->header('X-Ad-Spend-Token'))) {
            return response()->json(['ok' => false, 'error' => 'not_allowed'], 403);
        }

        $data = $request->validate([
            'account' => ['required', 'string', 'max:40'],
            'currency' => ['required', 'string', 'size:3', 'alpha'],
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'rows' => ['present', 'array', 'max:20000'],
            'rows.*.date' => ['required', 'date_format:Y-m-d'],
            'rows.*.campaign_id' => ['nullable', 'string', 'max:40'],
            'rows.*.campaign' => ['nullable', 'string', 'max:255'],
            'rows.*.cost_micros' => ['required', 'numeric', 'min:0'],
            'rows.*.clicks' => ['nullable', 'numeric', 'min:0'],
            'rows.*.impressions' => ['nullable', 'numeric', 'min:0'],
            'rows.*.conversions' => ['nullable', 'numeric', 'min:0'],
        ]);

        $kept = AdSpendFeed::keep($data);
        if ($kept['refused'] ?? false) {
            return response()->json([
                'ok' => false,
                'error' => 'nothing_sent',
                'message' => 'No cost was sent for days the site holds '.$kept['held'].' rows of advertising cost for. Nothing was changed.',
            ], 409);
        }

        return response()->json(['ok' => true] + $kept);
    }
}

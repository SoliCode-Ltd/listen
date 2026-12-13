<?php

namespace App\Http\Controllers;

use App\Support\Billing\AdsConversionsLink;
use Illuminate\Http\Response;

/**
 * GET /api/ads-conversions/{token}/purchases.csv and /trials.csv: the paid sales
 * that came from a Google Ads click, fetched every day by a schedule inside the
 * Google Ads account (App\Support\Billing\AdsConversionsLink). Only the address
 * carrying the site's secret answers; any other is "not found", with nothing said.
 */
class AdsConversionsController extends Controller
{
    /** Never kept by a browser, a proxy or the CDN (which keeps .csv files by default), never listed. */
    private const HEADERS = ['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex'];

    public function purchases(string $token): Response
    {
        return $this->file($token, AdsConversionsLink::PURCHASES);
    }

    public function trials(string $token): Response
    {
        return $this->file($token, AdsConversionsLink::TRIALS);
    }

    private function file(string $token, string $file): Response
    {
        if (! AdsConversionsLink::accepts($token)) {
            return response('', 404, self::HEADERS);
        }

        $csv = AdsConversionsLink::csv($file);
        // The file is given even if the note of it cannot be written.
        rescue(fn () => AdsConversionsLink::fetched($file));

        return response($csv, 200, ['Content-Type' => 'text/csv; charset=utf-8'] + self::HEADERS);
    }
}

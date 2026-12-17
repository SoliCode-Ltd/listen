<?php

namespace App\Support\Billing;

use App\Models\SiteSetting;
use App\Services\Billing\PurchaseAdsConversionExport;
use App\Services\Billing\TrialAdsConversionExport;
use Illuminate\Support\Str;

/**
 * The paid sales that came from a Google Ads click, fetched by the Google Ads
 * account itself: a schedule there (Goals → Conversions → Uploads → Schedules,
 * source HTTPS) asks every day for the two files the admin's "Export … for
 * Google Ads" buttons download, at /api/ads-conversions/{secret}/purchases.csv
 * and /trials.csv (App\Http\Controllers\AdsConversionsController). Billing →
 * Spending → "Google Ads sales links" shows the two addresses.
 *
 * Google's fetcher only asks for an address, so the secret is part of it. The
 * files hold no names or emails: a click id, the conversion's name, its time,
 * the amount and the currency. A sale Google already has is skipped by Google,
 * so the same 90 days are sent each day.
 */
final class AdsConversionsLink
{
    public const TOKEN_SETTING = 'ads_conversions_link_token';

    public const LAST_FETCHED_SETTING = 'ads_conversions_link_last_fetched';

    public const PURCHASES = 'purchases';

    public const TRIALS = 'trials';

    /** The secret in the two addresses, made the first time an admin asks for them. */
    public static function token(): string
    {
        $token = trim((string) SiteSetting::get(self::TOKEN_SETTING, ''));
        if ($token === '') {
            $token = Str::random(48);
            SiteSetting::set(self::TOKEN_SETTING, $token, 'billing');
        }

        return $token;
    }

    /** Never makes a secret: until an admin has asked for the addresses, nothing is accepted. */
    public static function accepts(?string $given): bool
    {
        $token = trim((string) SiteSetting::get(self::TOKEN_SETTING, ''));

        return $token !== '' && is_string($given) && hash_equals($token, trim($given));
    }

    /** A new secret: the addresses now in Google Ads stop answering until the new ones are put there. */
    public static function renewToken(): string
    {
        SiteSetting::set(self::TOKEN_SETTING, $token = Str::random(48), 'billing');

        return $token;
    }

    /** The full address of one of the two files, with the secret in it. */
    public static function url(string $file): string
    {
        return rtrim((string) config('app.url'), '/').'/api/ads-conversions/'.self::token().'/'.$file.'.csv';
    }

    /** The file itself: exactly what the admin's download button gives. */
    public static function csv(string $file): string
    {
        return $file === self::TRIALS
            ? app(TrialAdsConversionExport::class)->csv()
            : app(PurchaseAdsConversionExport::class)->csv();
    }

    /** Remembers that a file was just fetched, so the admin can see the schedule is running. */
    public static function fetched(string $file): void
    {
        SiteSetting::set(self::LAST_FETCHED_SETTING, json_encode([$file => now()->toIso8601String()] + self::lastFetched()), 'billing');
    }

    /** @return array<string, string> When each file was last fetched, by its name. */
    public static function lastFetched(): array
    {
        $last = json_decode((string) SiteSetting::get(self::LAST_FETCHED_SETTING, ''), true);

        return is_array($last) ? array_filter($last, 'is_string') : [];
    }
}

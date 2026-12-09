<?php

namespace App\Support\Billing;

use App\Models\Expense;
use App\Models\SiteSetting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Advertising cost that arrives by itself: a small script inside the Google Ads
 * account (Billing → Spending → "Automatic Google Ads spend" shows it, ready to
 * paste) sends the last weeks' cost, a day and a campaign at a time, to
 * /api/ad-spend (App\Http\Controllers\AdSpendController). Each day is kept as
 * spending in the account's own currency, and a day sent again replaces itself,
 * so a cost Google corrects afterwards is corrected here too.
 *
 * The cost is what Google Ads reports for the clicks. Any tax or fee added on the
 * invoice is not in it; that is kept by hand if there is one.
 */
final class AdSpendFeed
{
    public const TOKEN_SETTING = 'ad_spend_token';

    public const LAST_RECEIVED_SETTING = 'ad_spend_last_received';

    /** The secret the script sends, made the first time it is asked for. */
    public static function token(): string
    {
        $token = trim((string) SiteSetting::get(self::TOKEN_SETTING, ''));
        if ($token === '') {
            $token = Str::random(48);
            SiteSetting::set(self::TOKEN_SETTING, $token, 'billing');
        }

        return $token;
    }

    public static function accepts(?string $given): bool
    {
        $token = trim((string) SiteSetting::get(self::TOKEN_SETTING, ''));

        return $token !== '' && is_string($given) && hash_equals($token, trim($given));
    }

    /** A new secret: the script in the account stops being accepted until it is pasted again. */
    public static function renewToken(): string
    {
        SiteSetting::set(self::TOKEN_SETTING, $token = Str::random(48), 'billing');

        return $token;
    }

    /**
     * Keeps what the script sent. Every day from 'from' to 'to' is replaced by what
     * was sent for it: a campaign's day no longer sent (its cost corrected to
     * nothing) is removed.
     *
     * @param  array{account: string, currency: string, from: string, to: string, rows: list<array<string, mixed>>}  $data
     * @return array{kept: int, removed: int, days: int, total_minor: int, currency: string}
     */
    public static function keep(array $data): array
    {
        $account = preg_replace('/[^0-9A-Za-z_-]/', '', (string) $data['account']) ?: 'account';
        $currency = strtoupper((string) $data['currency']);
        $from = Carbon::parse((string) $data['from'])->format('Y-m-d');
        $to = Carbon::parse((string) $data['to'])->format('Y-m-d');
        $prefix = Expense::SOURCE_GOOGLE_ADS.':'.$account.':';

        // One row for a campaign's day, however the script split it.
        $days = [];
        foreach ($data['rows'] as $row) {
            $day = Carbon::parse((string) $row['date'])->format('Y-m-d');
            if ($day < $from || $day > $to) {
                continue;
            }
            $campaign = preg_replace('/[^0-9A-Za-z_-]/', '', (string) ($row['campaign_id'] ?? '')) ?: 'all';
            $key = $day.':'.$campaign;
            $days[$key] ??= ['day' => $day, 'campaign_id' => $campaign, 'campaign' => '', 'micros' => 0, 'clicks' => 0, 'impressions' => 0, 'conversions' => 0.0];
            $days[$key]['campaign'] = mb_substr(trim((string) ($row['campaign'] ?? '')), 0, 120) ?: $days[$key]['campaign'];
            $days[$key]['micros'] += max(0, (int) round((float) ($row['cost_micros'] ?? 0)));
            $days[$key]['clicks'] += max(0, (int) ($row['clicks'] ?? 0));
            $days[$key]['impressions'] += max(0, (int) ($row['impressions'] ?? 0));
            $days[$key]['conversions'] += max(0.0, (float) ($row['conversions'] ?? 0));
        }

        return DB::transaction(function () use ($days, $prefix, $account, $currency, $from, $to): array {
            $kept = 0;
            $total = 0;
            $references = [];
            foreach ($days as $key => $day) {
                // A millionth of the currency to its hundredth.
                $minor = (int) round($day['micros'] / 10_000);
                if ($minor <= 0) {
                    continue;
                }
                $references[] = $reference = $prefix.$key;
                Expense::query()->updateOrCreate(['reference' => $reference], [
                    'category' => Expense::ADS,
                    'label' => 'Google Ads'.($day['campaign'] !== '' ? ' · '.$day['campaign'] : ''),
                    'amount_minor' => $minor,
                    'currency' => $currency,
                    'spent_on' => $day['day'],
                    'repeats_monthly' => false,
                    'source' => Expense::SOURCE_GOOGLE_ADS,
                    'meta' => ['account' => $account, 'campaign_id' => $day['campaign_id'], 'clicks' => $day['clicks'],
                        'impressions' => $day['impressions'], 'conversions' => round($day['conversions'], 2)],
                ]);
                $kept++;
                $total += $minor;
            }

            $removed = Expense::query()
                ->where('source', Expense::SOURCE_GOOGLE_ADS)
                ->where('reference', 'like', $prefix.'%')
                ->whereDate('spent_on', '>=', $from)
                ->whereDate('spent_on', '<=', $to)
                ->when($references !== [], fn ($q) => $q->whereNotIn('reference', $references))
                ->delete();

            SiteSetting::set(self::LAST_RECEIVED_SETTING, json_encode([
                'at' => now()->toIso8601String(), 'account' => $account, 'currency' => $currency,
                'from' => $from, 'to' => $to, 'rows' => $kept, 'total_minor' => $total,
            ]), 'billing');

            return ['kept' => $kept, 'removed' => (int) $removed, 'days' => count(array_unique(array_column($days, 'day'))), 'total_minor' => $total, 'currency' => $currency];
        });
    }

    /** @return array{at: string, account: string, currency: string, from: string, to: string, rows: int, total_minor: int}|null */
    public static function lastReceived(): ?array
    {
        $last = json_decode((string) SiteSetting::get(self::LAST_RECEIVED_SETTING, ''), true);

        return is_array($last) && isset($last['at']) ? $last : null;
    }

    public static function endpoint(): string
    {
        return rtrim((string) config('app.url'), '/').'/api/ad-spend';
    }

    /**
     * The script to paste into Google Ads (Tools → Bulk actions → Scripts), with
     * this site's address and secret in it.
     */
    public static function script(): string
    {
        $url = self::endpoint();
        $token = self::token();

        return <<<JS
/**
 * Sends this account's advertising cost to the site, a day and a campaign at a time.
 * Paste it in Google Ads: Tools, Bulk actions, Scripts, New script. Authorise it,
 * run it once, then set it to run every day. It only reads cost and sends it;
 * it changes nothing in the account.
 */
var SITE_URL = '{$url}';
var SITE_TOKEN = '{$token}';
// Google corrects recent costs for a while: the last 35 days are sent again each time.
var DAYS = 35;

function main() {
  var account = AdsApp.currentAccount();
  var zone = account.getTimeZone();
  var day = function (date) { return Utilities.formatDate(date, zone, 'yyyy-MM-dd'); };
  var to = new Date();
  var from = new Date(to.getTime() - DAYS * 24 * 60 * 60 * 1000);

  var query = 'SELECT segments.date, campaign.id, campaign.name, metrics.cost_micros, metrics.clicks, metrics.impressions, metrics.conversions '
    + "FROM campaign WHERE segments.date BETWEEN '" + day(from) + "' AND '" + day(to) + "' AND metrics.cost_micros > 0";
  var rows = [];
  var found = AdsApp.search(query);
  while (found.hasNext()) {
    var row = found.next();
    var metrics = row.metrics || {};
    var micros = metrics.costMicros !== undefined ? metrics.costMicros : metrics.cost_micros;
    rows.push({
      date: row.segments.date,
      campaign_id: String(row.campaign.id),
      campaign: row.campaign.name,
      cost_micros: Number(micros || 0),
      clicks: Number(metrics.clicks || 0),
      impressions: Number(metrics.impressions || 0),
      conversions: Number(metrics.conversions || 0)
    });
  }

  var reply = UrlFetchApp.fetch(SITE_URL, {
    method: 'post',
    contentType: 'application/json',
    headers: { 'X-Ad-Spend-Token': SITE_TOKEN },
    payload: JSON.stringify({ account: account.getCustomerId(), currency: account.getCurrencyCode(), from: day(from), to: day(to), rows: rows }),
    muteHttpExceptions: true
  });
  Logger.log(reply.getResponseCode() + ' ' + reply.getContentText());
  if (reply.getResponseCode() !== 200) {
    throw new Error('The site did not take the figures: ' + reply.getResponseCode());
  }
}
JS;
    }
}

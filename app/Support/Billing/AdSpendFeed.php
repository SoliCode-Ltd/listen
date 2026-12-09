<?php

namespace App\Support\Billing;

use App\Models\Expense;
use App\Models\SiteSetting;
use App\Services\Analytics\BusinessStatsService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Advertising cost that arrives by itself: a small script inside the Google Ads
 * account (Billing → Spending → "Automatic Google Ads spend" shows it, ready to
 * paste) sends the account's cost, a day and a campaign at a time, to
 * /api/ad-spend (App\Http\Controllers\AdSpendController). Every run sends every
 * day since the account's first (SINCE in the script), so the months before the
 * script was set up are filled in by its first run, and a cost Google corrects
 * afterwards, however late, is corrected here too. Each day is kept as spending
 * in the account's own currency; a day sent again replaces itself, and only what
 * changed is written.
 *
 * The cost is what Google Ads reports for the clicks. Any tax or fee added on the
 * invoice is not in it; that is kept by hand if there is one.
 */
final class AdSpendFeed
{
    public const TOKEN_SETTING = 'ad_spend_token';

    public const LAST_RECEIVED_SETTING = 'ad_spend_last_received';

    /** The first day the script asks Google Ads for: before the business advertised at all. */
    public const SINCE = '2026-01-01';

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
     * nothing) is removed. One thing is refused: a run that sends no cost at all for
     * days the site holds cost for. Google does not take a whole account's cost back,
     * so that is a run that went wrong, and it must not empty the months.
     *
     * @param  array{account: string, currency: string, from: string, to: string, rows: list<array<string, mixed>>}  $data
     * @return array{kept: int, changed: int, removed: int, days: int, total_minor: int, currency: string, refused?: true, held?: int}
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

        // One forgetting of the dashboard's kept figures for the whole of it, not one for each day.
        $result = Expense::withoutEvents(fn (): array => DB::transaction(function () use ($days, $prefix, $account, $currency, $from, $to): array {
            // What is kept for these days now: only a day that changed is written.
            $kept = Expense::query()
                ->where('source', Expense::SOURCE_GOOGLE_ADS)
                ->where('reference', 'like', $prefix.'%')
                ->whereDate('spent_on', '>=', $from)
                ->whereDate('spent_on', '<=', $to)
                ->get()
                ->keyBy('reference');

            $costs = array_filter($days, fn (array $day): bool => (int) round($day['micros'] / 10_000) > 0);
            if ($costs === [] && $kept->isNotEmpty()) {
                return ['kept' => 0, 'changed' => 0, 'removed' => 0, 'days' => 0, 'total_minor' => 0, 'currency' => $currency, 'refused' => true, 'held' => $kept->count()];
            }

            $rows = 0;
            $written = 0;
            $total = 0;
            $references = [];
            foreach ($days as $key => $day) {
                // A millionth of the currency to its hundredth.
                $minor = (int) round($day['micros'] / 10_000);
                if ($minor <= 0) {
                    continue;
                }
                $reference = $prefix.$key;
                $references[$reference] = true;
                $rows++;
                $total += $minor;
                $values = [
                    'category' => Expense::ADS,
                    'label' => 'Google Ads'.($day['campaign'] !== '' ? ' · '.$day['campaign'] : ''),
                    'amount_minor' => $minor,
                    'currency' => $currency,
                    'spent_on' => $day['day'],
                    'repeats_monthly' => false,
                    'source' => Expense::SOURCE_GOOGLE_ADS,
                    'meta' => ['account' => $account, 'campaign_id' => $day['campaign_id'], 'clicks' => $day['clicks'],
                        'impressions' => $day['impressions'], 'conversions' => round($day['conversions'], 2)],
                ];
                $expense = $kept->get($reference) ?? new Expense(['reference' => $reference]);
                $expense->fill($values);
                if (! $expense->exists || $expense->isDirty()) {
                    $expense->save();
                    $written++;
                }
            }

            // A campaign's day no longer sent: its cost was corrected to nothing.
            $gone = $kept->reject(fn (Expense $expense): bool => isset($references[$expense->reference]));
            $gone->each->delete();

            SiteSetting::set(self::LAST_RECEIVED_SETTING, json_encode([
                'at' => now()->toIso8601String(), 'account' => $account, 'currency' => $currency,
                'from' => $from, 'to' => $to, 'rows' => $rows, 'total_minor' => $total,
            ]), 'billing');

            return ['kept' => $rows, 'changed' => $written, 'removed' => $gone->count(), 'days' => count(array_unique(array_column($days, 'day'))), 'total_minor' => $total, 'currency' => $currency];
        }));
        if ($result['changed'] > 0 || $result['removed'] > 0) {
            rescue(fn () => BusinessStatsService::forgetSnapshots(), null, false);
        }

        return $result;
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
        $since = self::SINCE;

        return <<<JS
/**
 * Sends this account's advertising cost to the site, a day and a campaign at a time.
 * Paste it in Google Ads: Tools, Bulk actions, Scripts, New script. Authorise it,
 * run it once, then set it to run every day. It only reads cost and sends it;
 * it changes nothing in the account.
 */
var SITE_URL = '{$url}';
var SITE_TOKEN = '{$token}';
// Every run sends every day from this one on, so earlier months are filled in by
// the first run and a cost Google corrects later is corrected on the site too.
var SINCE = '{$since}';
// Days are sent in parts of about this many rows.
var ROWS_A_PART = 4000;

function main() {
  var account = AdsApp.currentAccount();
  var today = Utilities.formatDate(new Date(), account.getTimeZone(), 'yyyy-MM-dd');

  var query = 'SELECT segments.date, campaign.id, campaign.name, metrics.cost_micros, metrics.clicks, metrics.impressions, metrics.conversions '
    + "FROM campaign WHERE segments.date BETWEEN '" + SINCE + "' AND '" + today + "' AND metrics.cost_micros > 0 ORDER BY segments.date";
  var rows = [];
  var found = AdsApp.search(query);
  while (found.hasNext()) {
    var row = found.next();
    var metrics = row.metrics || {};
    var micros = metrics.costMicros !== undefined ? metrics.costMicros : metrics.cost_micros;
    // Only days with a cost were asked for: a row without one means the cost could not be read.
    if (!(Number(micros) > 0)) {
      throw new Error('Google Ads gave ' + row.segments.date + ' without its cost. Nothing was sent to the site.');
    }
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

  // The account's own cost for each day, whatever it was spent on. Where a day's campaigns come
  // to less than it (a campaign the first list left out), the rest is sent under its own name,
  // so that each month on the site is the whole of what the account spent in it.
  var listed = {};
  for (var r = 0; r < rows.length; r++) {
    listed[rows[r].date] = (listed[rows[r].date] || 0) + rows[r].cost_micros;
  }
  var whole = AdsApp.search("SELECT segments.date, metrics.cost_micros FROM customer WHERE segments.date BETWEEN '" + SINCE + "' AND '" + today + "'");
  while (whole.hasNext()) {
    var day = whole.next();
    var dayMetrics = day.metrics || {};
    var dayMicros = dayMetrics.costMicros !== undefined ? dayMetrics.costMicros : dayMetrics.cost_micros;
    if (dayMicros === undefined || dayMicros === null || isNaN(Number(dayMicros))) {
      throw new Error('Google Ads gave ' + day.segments.date + ' without the account\'s cost. Nothing was sent to the site.');
    }
    // Today is still being counted, and the two lists are read a moment apart: it is compared from tomorrow.
    if (day.segments.date === today) {
      continue;
    }
    var rest = Number(dayMicros) - (listed[day.segments.date] || 0);
    if (rest > 0) {
      rows.push({ date: day.segments.date, campaign_id: 'other', campaign: 'Not under a campaign listed', cost_micros: rest, clicks: 0, impressions: 0, conversions: 0 });
    } else if (rest <= -10000) {
      Logger.log(day.segments.date + ': the campaigns come to more than the account\'s own figure by ' + (-rest / 1000000).toFixed(2) + '. The campaigns\' figures were sent.');
    }
  }
  rows.sort(function (a, b) {
    if (a.date !== b.date) { return a.date < b.date ? -1 : 1; }
    return a.campaign_id < b.campaign_id ? -1 : (a.campaign_id > b.campaign_id ? 1 : 0);
  });

  // The site keeps hundredths of the currency. Each row is sent as a whole number of them, with
  // what is left over carried to the next row of the same month, so that the rows of a month add
  // up to the month's own cost rounded once. (A page of the account that adds campaigns each
  // already rounded can differ from that by a hundredth.)
  var months = {};
  var monthNames = [];
  var carried = 0;
  var hundredthsSoFar = 0;
  var whole_rows = [];
  for (var m = 0; m < rows.length; m++) {
    var month = rows[m].date.slice(0, 7);
    if (months[month] === undefined) {
      months[month] = 0;
      monthNames.push(month);
      carried = 0;
      hundredthsSoFar = 0;
    }
    carried += rows[m].cost_micros;
    var hundredths = Math.round(carried / 10000) - hundredthsSoFar;
    hundredthsSoFar += hundredths;
    months[month] += hundredths;
    if (hundredths > 0) {
      rows[m].cost_micros = hundredths * 10000;
      whole_rows.push(rows[m]);
    }
  }
  rows = whole_rows;
  // Each month's cost, to compare with the account's own pages.
  for (var n = 0; n < monthNames.length; n++) {
    Logger.log(monthNames[n] + ': ' + (months[monthNames[n]] / 100).toFixed(2) + ' ' + account.getCurrencyCode());
  }

  // Parts that follow one another day by day, with no day left between them.
  var from = SINCE;
  var part = [];
  var sent = 0;
  for (var i = 0; i < rows.length; i++) {
    if (part.length >= ROWS_A_PART && rows[i].date !== part[part.length - 1].date) {
      var to = part[part.length - 1].date;
      sent += send(account, from, to, part);
      from = dayAfter(to);
      part = [];
    }
    part.push(rows[i]);
  }
  sent += send(account, from, today, part);
  Logger.log('Sent ' + sent + ' rows, ' + SINCE + ' to ' + today + '.');
}

function send(account, from, to, rows) {
  var reply = UrlFetchApp.fetch(SITE_URL, {
    method: 'post',
    contentType: 'application/json',
    headers: { 'X-Ad-Spend-Token': SITE_TOKEN },
    payload: JSON.stringify({ account: account.getCustomerId(), currency: account.getCurrencyCode(), from: from, to: to, rows: rows }),
    muteHttpExceptions: true
  });
  Logger.log(from + ' to ' + to + ': ' + reply.getResponseCode() + ' ' + reply.getContentText());
  if (reply.getResponseCode() !== 200) {
    throw new Error('The site did not take the figures for ' + from + ' to ' + to + ': ' + reply.getResponseCode());
  }
  return rows.length;
}

function dayAfter(day) {
  var parts = day.split('-');
  var next = new Date(Date.UTC(Number(parts[0]), Number(parts[1]) - 1, Number(parts[2]) + 1));
  return next.toISOString().slice(0, 10);
}
JS;
    }
}

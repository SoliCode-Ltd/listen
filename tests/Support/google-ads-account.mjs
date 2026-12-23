// A made-up Google Ads account for tests/Feature/SpendingTest.php: runs the site's
// script (App\Support\Billing\AdSpendFeed::script()) as Google Ads would, and
// prints what it would have sent to the site, one request after another.
//
//   node google-ads-account.mjs <script file> <scenario json file>
//
// The scenario: { "now": ISO time, "timezone": "Africa/Cairo", "rows": [{date, id, name, micros, clicks, impressions, conversions}],
//   "cost_field": "costMicros" (as Google gives it, the default), "cost_micros", or "none" (a row whose cost cannot be read),
//   "account_cost_field": the same, for the account's own cost of each day }
// A row with "unlisted": true is in the account's own cost for its day, but is not in the list of campaigns.
// What the script logs is printed as "log" when the scenario has "show_log": true.
import fs from 'node:fs';
import vm from 'node:vm';

const source = fs.readFileSync(process.argv[2], 'utf8');
const scenario = JSON.parse(fs.readFileSync(process.argv[3], 'utf8'));
const now = Date.parse(scenario.now);
const sent = [];
const logged = [];

const account = {
  AdsApp: {
    currentAccount: () => ({
      getTimeZone: () => scenario.timezone,
      getCustomerId: () => '123-456-7890',
      getCurrencyCode: () => 'EGP',
    }),
    // Rows come back as Google Ads scripts give them: names in camel case, whole numbers as text.
    search: (query) => {
      const [, from, to] = query.match(/BETWEEN '([^']+)' AND '([^']+)'/);
      const within = scenario.rows.filter((row) => row.date >= from && row.date <= to);
      if (/FROM customer\b/.test(query)) {
        // The account's own cost: one row a day, every campaign in it, listed or not.
        const days = new Map();
        for (const row of within) {
          days.set(row.date, (days.get(row.date) || 0) + row.micros);
        }
        const totals = [...days.entries()];
        let at = 0;
        return {
          hasNext: () => at < totals.length,
          next: () => {
            const [date, micros] = totals[at++];
            const metrics = {};
            const field = scenario.account_cost_field || scenario.cost_field || 'costMicros';
            if (field !== 'none') {
              metrics[field] = String(micros);
            }
            return { segments: { date }, metrics };
          },
        };
      }
      const rows = within.filter((row) => !row.unlisted);
      let next = 0;
      return {
        hasNext: () => next < rows.length,
        next: () => {
          const row = rows[next++];
          const metrics = { clicks: String(row.clicks), impressions: String(row.impressions), conversions: row.conversions };
          const field = scenario.cost_field || 'costMicros';
          if (field !== 'none') {
            metrics[field] = String(row.micros);
          }
          return { segments: { date: row.date }, campaign: { id: row.id, name: row.name }, metrics };
        },
      };
    },
  },
  Utilities: {
    formatDate: (date, zone) => new Intl.DateTimeFormat('en-CA', { timeZone: zone, year: 'numeric', month: '2-digit', day: '2-digit' }).format(date),
  },
  UrlFetchApp: {
    fetch: (url, options) => {
      sent.push({ url, method: options.method, type: options.contentType, headers: options.headers, body: JSON.parse(options.payload) });
      return { getResponseCode: () => 200, getContentText: () => '{"ok":true}' };
    },
  },
  Logger: { log: (line) => { logged.push(String(line)); } },
  Date: class extends Date {
    constructor(...given) {
      if (given.length) super(...given); else super(now);
    }
  },
};

vm.createContext(account);
try {
  vm.runInContext(source + '\n;main();', account);
} catch (error) {
  // As in Google Ads: the run fails and shows why. What had been sent before it is printed all the same.
  process.stderr.write(String(error && error.message ? error.message : error));
  process.stdout.write(JSON.stringify(scenario.show_log ? { sent, log: logged } : sent));
  process.exit(1);
}
process.stdout.write(JSON.stringify(scenario.show_log ? { sent, log: logged } : sent));

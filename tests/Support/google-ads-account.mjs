// A made-up Google Ads account for tests/Feature/SpendingTest.php: runs the site's
// script (App\Support\Billing\AdSpendFeed::script()) as Google Ads would, and
// prints what it would have sent to the site, one request after another.
//
//   node google-ads-account.mjs <script file> <scenario json file>
//
// The scenario: { "now": ISO time, "timezone": "Africa/Cairo", "rows": [{date, id, name, micros, clicks, impressions, conversions}] }
import fs from 'node:fs';
import vm from 'node:vm';

const source = fs.readFileSync(process.argv[2], 'utf8');
const scenario = JSON.parse(fs.readFileSync(process.argv[3], 'utf8'));
const now = Date.parse(scenario.now);
const sent = [];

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
      const rows = scenario.rows.filter((row) => row.date >= from && row.date <= to);
      let next = 0;
      return {
        hasNext: () => next < rows.length,
        next: () => {
          const row = rows[next++];
          return {
            segments: { date: row.date },
            campaign: { id: row.id, name: row.name },
            metrics: { costMicros: String(row.micros), clicks: String(row.clicks), impressions: String(row.impressions), conversions: row.conversions },
          };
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
  Logger: { log: () => {} },
  Date: class extends Date {
    constructor(...given) {
      if (given.length) super(...given); else super(now);
    }
  },
};

vm.createContext(account);
vm.runInContext(source + '\n;main();', account);
process.stdout.write(JSON.stringify(sent));

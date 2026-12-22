<?php

namespace App\Support\Billing;

use App\Models\SiteSetting;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;

/**
 * Google Cloud's own record of what the AI provider charged: the billing export
 * Google writes to a BigQuery table, read with a key that may only read it
 * (Billing → Spending → "Google Cloud bill" keeps the key and the table's name).
 *
 * This reads and shows; it writes nothing to Spending. A provider's bill takes
 * the place of the site's own count in a month's profit and is the only source of
 * the investors' margin, so no bill is taken from the table until its figures are
 * seen to give Google's own invoices. Google fills a new export over several
 * days, and a month read while it is still filling would be a wrong bill.
 *
 * The key is kept encrypted and is never shown again; only the address of the
 * account it belongs to is.
 */
final class GoogleCloudBilling
{
    public const KEY_SETTING = 'google_cloud_billing_key';

    public const TABLE_SETTING = 'google_cloud_billing_table';

    public const LAST_CHECK_SETTING = 'google_cloud_billing_last_check';

    private const GROUP = 'billing';

    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const API = 'https://bigquery.googleapis.com/bigquery/v2';

    /** Reading only. What the key may read is set on its account in Google Cloud. */
    private const SCOPE = 'https://www.googleapis.com/auth/bigquery.readonly';

    /** The table's full name: project, dataset and table, with dots between them. */
    private const TABLE_PATTERN = '/^[a-z][a-z0-9-]{4,29}\.[A-Za-z0-9_]{1,1024}\.[A-Za-z0-9_]{1,1024}$/';

    /** @return array{client_email: string, private_key: string, project_id: string}|null */
    public static function key(): ?array
    {
        $stored = SiteSetting::query()->where('key', self::KEY_SETTING)->value('value');
        $json = is_string($stored) && $stored !== '' ? rescue(fn () => Crypt::decryptString($stored), null, false) : null;
        $key = is_string($json) ? json_decode($json, true) : null;

        return is_array($key) && isset($key['client_email'], $key['private_key'], $key['project_id']) ? $key : null;
    }

    /** The account the key belongs to: shown in the admin, so the owner sees which key is kept. */
    public static function account(): ?string
    {
        return self::key()['client_email'] ?? null;
    }

    public static function table(): ?string
    {
        $table = trim((string) SiteSetting::query()->where('key', self::TABLE_SETTING)->value('value'));

        return preg_match(self::TABLE_PATTERN, $table) === 1 ? $table : null;
    }

    public static function connected(): bool
    {
        return self::key() !== null && self::table() !== null;
    }

    /**
     * Keeps the key file's contents (encrypted) and the table's name.
     * An empty key leaves the one already kept as it is.
     *
     * @throws InvalidArgumentException said in plain words, to show beside the field
     */
    public static function keep(?string $keyJson, string $table): void
    {
        $table = trim(trim($table), '`');
        if (preg_match(self::TABLE_PATTERN, $table) !== 1) {
            throw new InvalidArgumentException('The table\'s full name is three parts with dots between them: the project, the dataset and the table.');
        }

        $keyJson = trim((string) $keyJson);
        if ($keyJson === '' && self::key() === null) {
            throw new InvalidArgumentException('Choose the key file Google Cloud gave for the account that reads the billing table.');
        }
        if ($keyJson !== '') {
            $key = json_decode($keyJson, true);
            if (! is_array($key) || ($key['type'] ?? null) !== 'service_account') {
                throw new InvalidArgumentException('This is not a service account\'s key file from Google Cloud (a .json file).');
            }
            foreach (['client_email', 'private_key', 'project_id'] as $part) {
                if (! is_string($key[$part] ?? null) || trim($key[$part]) === '') {
                    throw new InvalidArgumentException('The key file is missing its "'.$part.'".');
                }
            }
            if (@openssl_pkey_get_private($key['private_key']) === false) {
                throw new InvalidArgumentException('The key inside the file cannot be read. Download a new key file and choose that one.');
            }
            SiteSetting::set(self::KEY_SETTING, Crypt::encryptString(json_encode(array_intersect_key($key, array_flip(['client_email', 'private_key', 'project_id', 'private_key_id'])))), self::GROUP);
        }
        SiteSetting::set(self::TABLE_SETTING, $table, self::GROUP);
    }

    /** Throws the key away. The table's name stays. */
    public static function forget(): void
    {
        SiteSetting::query()->whereIn('key', [self::KEY_SETTING, self::LAST_CHECK_SETTING])->delete();
        foreach ([self::KEY_SETTING, self::LAST_CHECK_SETTING] as $key) {
            cache()->forget('site_setting.'.$key);
        }
    }

    /** What the last look found, as kept for the admin page. */
    public static function lastCheck(): ?array
    {
        $kept = json_decode((string) SiteSetting::query()->where('key', self::LAST_CHECK_SETTING)->value('value'), true);

        return is_array($kept) ? $kept : null;
    }

    /**
     * What the table holds now, by invoice month. Amounts are millionths of the
     * table's currency, whole numbers, so they add up exactly.
     *
     * For each month: 'use' is what was used after Google's own savings, 'tax' every
     * tax row, 'adjustments' what Google moved off or onto the invoice, 'rounding' its
     * rounding row, and 'all' their sum, which is the month's invoice once the month
     * is whole. 'lines' are the same by kind of row, service and whether a project is
     * named.
     *
     * @return array{table: string, read_at: string, rows: int, first_use: ?string, last_use: ?string, last_filled: ?string, currency: list<string>,
     *     months: array<string, array{use: int, tax: int, adjustments: int, rounding: int, all: int, rows: int, last_use: ?string, lines: list<array<string, mixed>>}>}
     *
     * @throws RuntimeException when Google refuses or cannot be reached, with Google's own reason
     */
    public function look(bool $remember = true): array
    {
        $table = self::table();
        if ($table === null || self::key() === null) {
            throw new RuntimeException('The key file and the table\'s name are not both kept yet.');
        }

        $credits = '(SELECT IFNULL(SUM(c.amount), 0) FROM UNNEST(credits) c)';
        $time = fn (string $of): string => "FORMAT_TIMESTAMP('%Y-%m-%dT%H:%M:%SZ', {$of})";
        $lines = $this->query(
            'SELECT invoice.month AS invoice_month, cost_type, currency, service.description AS service, project.id IS NULL AS no_project, '
            ."CAST(ROUND(SUM(CAST(cost AS BIGNUMERIC)) * 1000000) AS INT64) AS cost, CAST(ROUND(SUM(CAST({$credits} AS BIGNUMERIC)) * 1000000) AS INT64) AS credits, "
            .$time('MIN(usage_start_time)').' AS first_use, '.$time('MAX(usage_end_time)').' AS last_use, '.$time('MAX(export_time)').' AS last_filled, COUNT(*) AS row_count '
            ."FROM `{$table}` GROUP BY 1, 2, 3, 4, 5 ORDER BY 1, 2, 4, 5"
        );

        $found = ['table' => $table, 'read_at' => now()->toIso8601String(), 'rows' => 0, 'first_use' => null, 'last_use' => null, 'last_filled' => null, 'currency' => [], 'months' => []];
        foreach ($lines as $line) {
            $digits = preg_replace('/\D/', '', (string) $line['invoice_month']);
            $month = strlen($digits) === 6 ? substr($digits, 0, 4).'-'.substr($digits, 4, 2) : 'unknown';
            $kind = (string) $line['cost_type'];
            $amount = (int) $line['cost'] + (int) $line['credits'];
            $rows = (int) $line['row_count'];

            $found['rows'] += $rows;
            $found['first_use'] = self::earlier($found['first_use'], $line['first_use']);
            $found['last_use'] = self::later($found['last_use'], $line['last_use']);
            $found['last_filled'] = self::later($found['last_filled'], $line['last_filled']);
            $found['currency'][(string) $line['currency']] = true;

            $found['months'][$month] ??= ['use' => 0, 'tax' => 0, 'adjustments' => 0, 'rounding' => 0, 'all' => 0, 'rows' => 0, 'last_use' => null, 'lines' => []];
            $its = &$found['months'][$month];
            $part = match ($kind) {
                'regular' => 'use',
                'tax' => 'tax',
                'adjustment' => 'adjustments',
                'rounding_error' => 'rounding',
                default => null,
            };
            if ($part !== null) {
                $its[$part] += $amount;
            }
            // A kind of row this does not know is still in the month's sum, and is seen in its lines.
            $its['all'] += $amount;
            $its['rows'] += $rows;
            if ($kind === 'regular') {
                $its['last_use'] = self::later($its['last_use'], $line['last_use']);
            }
            $its['lines'][] = ['kind' => $kind, 'service' => (string) $line['service'], 'no_project' => filter_var($line['no_project'], FILTER_VALIDATE_BOOLEAN),
                'cost' => (int) $line['cost'], 'credits' => (int) $line['credits'], 'rows' => $rows];
            unset($its);
        }
        $found['currency'] = array_keys($found['currency']);
        ksort($found['months']);

        if ($remember) {
            $kept = $found;
            foreach ($kept['months'] as &$month) {
                unset($month['lines']);
            }
            unset($month);
            SiteSetting::set(self::LAST_CHECK_SETTING, json_encode($kept), self::GROUP);
        }

        return $found;
    }

    /** Millionths as an amount: 37440000 is 37.44. */
    public static function amount(int $millionths): string
    {
        return ($millionths < 0 ? '−' : '').'$'.number_format(abs($millionths) / 1_000_000, 2);
    }

    private static function earlier(?string $a, mixed $b): ?string
    {
        $b = is_string($b) && $b !== '' ? $b : null;

        return $a === null || ($b !== null && $b < $a) ? ($b ?? $a) : $a;
    }

    private static function later(?string $a, mixed $b): ?string
    {
        $b = is_string($b) && $b !== '' ? $b : null;

        return $a === null || ($b !== null && $b > $a) ? ($b ?? $a) : $a;
    }

    /**
     * Runs one read-only query and gives its rows, each by its columns' names.
     *
     * @return list<array<string, mixed>>
     */
    private function query(string $sql): array
    {
        $key = self::key();
        $token = $this->accessToken($key);
        $project = rawurlencode($key['project_id']);

        $reply = Http::withToken($token)->acceptJson()->timeout(40)
            ->post(self::API."/projects/{$project}/queries", ['query' => $sql, 'useLegacySql' => false, 'timeoutMs' => 25000, 'maxResults' => 5000]);
        $this->refused($reply, 'Google did not run the query');

        // A query still running: its result is asked for again, a few times.
        for ($tries = 0; $reply->json('jobComplete') === false && $tries < 4; $tries++) {
            $job = rawurlencode((string) $reply->json('jobReference.jobId'));
            $reply = Http::withToken($token)->acceptJson()->timeout(40)
                ->get(self::API."/projects/{$project}/queries/{$job}", array_filter(['location' => $reply->json('jobReference.location'), 'timeoutMs' => 25000, 'maxResults' => 5000]));
            $this->refused($reply, 'Google did not give the query\'s result');
        }
        if ($reply->json('jobComplete') !== true) {
            throw new RuntimeException('Google was still working on the query. Try again in a minute.');
        }
        if ($reply->json('pageToken')) {
            throw new RuntimeException('The table gave more lines than are read in one go.');
        }

        $names = array_column((array) $reply->json('schema.fields'), 'name');
        $rows = [];
        foreach ((array) $reply->json('rows') as $row) {
            $cells = array_map(fn ($cell) => is_array($cell) ? ($cell['v'] ?? null) : null, (array) ($row['f'] ?? []));
            if (count($cells) !== count($names)) {
                throw new RuntimeException('Google\'s answer could not be read: a row does not have the query\'s columns.');
            }
            $rows[] = array_combine($names, $cells);
        }

        return $rows;
    }

    /** A short-lived pass, asked for with a note signed by the key. Asked for each time: a look is rare. */
    private function accessToken(array $key): string
    {
        $now = Carbon::now()->getTimestamp();
        $encode = fn (string $data): string => rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
        $unsigned = $encode(json_encode(['alg' => 'RS256', 'typ' => 'JWT']))
            .'.'.$encode(json_encode(['iss' => $key['client_email'], 'scope' => self::SCOPE, 'aud' => self::TOKEN_URL, 'iat' => $now, 'exp' => $now + 600]));
        $private = @openssl_pkey_get_private($key['private_key']);
        if ($private === false || ! openssl_sign($unsigned, $signature, $private, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('The key kept here cannot sign. Choose the key file again.');
        }

        $reply = Http::asForm()->acceptJson()->timeout(20)
            ->post(self::TOKEN_URL, ['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $unsigned.'.'.$encode($signature)]);
        $this->refused($reply, 'Google did not accept the key');
        $token = (string) $reply->json('access_token');
        if ($token === '') {
            throw new RuntimeException('Google did not accept the key: it gave no pass.');
        }

        return $token;
    }

    /** Google's own reason, when it says no. Never the key or the pass. */
    private function refused(Response $reply, string $what): void
    {
        if ($reply->successful()) {
            return;
        }
        $reason = $reply->json('error.message') ?? $reply->json('error_description') ?? $reply->json('error');
        $reason = is_string($reason) && $reason !== '' ? mb_substr($reason, 0, 300) : 'no reason given';

        throw new RuntimeException($what.' ('.$reply->status().'): '.$reason);
    }
}

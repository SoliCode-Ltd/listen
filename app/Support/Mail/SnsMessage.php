<?php

namespace App\Support\Mail;

use Illuminate\Support\Carbon;

/**
 * One message from Amazon's notification service (SNS), as it arrives at the site's endpoint
 * (App\Http\Controllers\EmailNoticesController), and the check that Amazon really signed it.
 *
 * Anyone can post to the endpoint, so the signature is the only proof. It is checked as Amazon's
 * documentation describes ("Verifying the signatures of Amazon SNS messages"):
 *
 * - The text that was signed is built from the message's own fields, each name and each value on
 *   its own line, in this fixed order. A notification: Message, MessageId, Subject (only when the
 *   message has one), Timestamp, TopicArn, Type. A subscription or unsubscribe confirmation:
 *   Message, MessageId, SubscribeURL, Timestamp, Token, TopicArn, Type. One line break ends it.
 * - SignatureVersion 1 is SHA1 with RSA (a topic's default), 2 is SHA256 with RSA.
 * - The signing certificate is fetched from the address the message names, which must be Amazon's
 *   own notification host for the topic's region, over https (trusted()).
 */
final class SnsMessage
{
    public const NOTIFICATION = 'Notification';

    public const SUBSCRIBE = 'SubscriptionConfirmation';

    public const UNSUBSCRIBE = 'UnsubscribeConfirmation';

    /** @param  array<string, string>  $fields */
    private function __construct(private readonly array $fields) {}

    /** The message in a request's body, or null when the body is not one. */
    public static function parse(string $body): ?self
    {
        $decoded = json_decode($body, true);
        if (! is_array($decoded)) {
            return null;
        }

        // Only plain text counts: a list where text belongs is not a message from Amazon.
        $fields = [];
        foreach (['Type', 'MessageId', 'TopicArn', 'Message', 'Timestamp', 'SignatureVersion', 'Signature', 'SigningCertURL', 'Subject', 'SubscribeURL', 'Token'] as $name) {
            if (! array_key_exists($name, $decoded) || $decoded[$name] === null) {
                continue;
            }
            if (! is_string($decoded[$name])) {
                return null;
            }
            $fields[$name] = $decoded[$name];
        }

        $message = new self($fields);
        $signed = $message->signedNames();
        if ($signed === null) {
            return null;
        }
        foreach ([...$signed, 'Signature', 'SigningCertURL', 'SignatureVersion'] as $name) {
            // Subject is the one signed field a notification may come without; a message's text may be empty.
            if ($name === 'Subject') {
                continue;
            }
            if (! isset($fields[$name]) || ($fields[$name] === '' && $name !== 'Message')) {
                return null;
            }
        }

        return $message;
    }

    public function type(): string
    {
        return $this->fields['Type'] ?? '';
    }

    public function id(): string
    {
        return $this->fields['MessageId'] ?? '';
    }

    public function topic(): string
    {
        return $this->fields['TopicArn'] ?? '';
    }

    public function message(): string
    {
        return $this->fields['Message'] ?? '';
    }

    public function subscribeUrl(): string
    {
        return $this->fields['SubscribeURL'] ?? '';
    }

    public function certificateUrl(): string
    {
        return $this->fields['SigningCertURL'] ?? '';
    }

    /** When Amazon made the message, by its own clock. */
    public function timestamp(): ?Carbon
    {
        try {
            return Carbon::parse($this->fields['Timestamp'] ?? '');
        } catch (\Throwable) {
            return null;
        }
    }

    /** The exact text Amazon signed. */
    public function stringToSign(): string
    {
        $text = '';
        foreach ($this->signedNames() ?? [] as $name) {
            if ($name === 'Subject' && ! isset($this->fields['Subject'])) {
                continue;
            }
            $text .= $name."\n".($this->fields[$name] ?? '')."\n";
        }

        return $text;
    }

    /** Whether this certificate's key made the message's signature. */
    public function signedBy(string $certificate): bool
    {
        $algorithm = match ($this->fields['SignatureVersion'] ?? '') {
            '1' => OPENSSL_ALGO_SHA1,
            '2' => OPENSSL_ALGO_SHA256,
            default => null,
        };
        $signature = base64_decode($this->fields['Signature'] ?? '', true);
        if ($algorithm === null || $signature === false || $signature === '') {
            return false;
        }

        try {
            $read = openssl_x509_read($certificate);
            if ($read === false) {
                return false;
            }
            // A certificate outside its own dates signs nothing.
            $facts = openssl_x509_parse($read);
            $now = time();
            if (! is_array($facts) || (int) ($facts['validFrom_time_t'] ?? PHP_INT_MAX) > $now || (int) ($facts['validTo_time_t'] ?? 0) < $now) {
                return false;
            }
            $key = openssl_pkey_get_public($read);
            if ($key === false || (openssl_pkey_get_details($key)['type'] ?? null) !== OPENSSL_KEYTYPE_RSA) {
                return false;
            }

            return openssl_verify($this->stringToSign(), $signature, $key, $algorithm) === 1;
        } catch (\Throwable) {
            return false;
        } finally {
            // Failed attempts leave lines in OpenSSL's own error list: emptied, so they are not read as someone else's.
            while (openssl_error_string() !== false) {
            }
        }
    }

    /** Amazon's notification host for a region. */
    public static function host(string $region): string
    {
        return 'sns.'.$region.'.amazonaws.com';
    }

    /**
     * Whether an address in a message is one the site may fetch: https, on Amazon's notification
     * host for the topic's region and nowhere else, with no port, sign-in or fragment in it. The
     * signing certificate's address must also be a .pem file with nothing after it.
     */
    public static function trusted(string $url, string $region, bool $certificate): bool
    {
        if ($url === '' || strlen($url) > 2000 || preg_match('/^[a-z0-9-]{1,40}$/', $region) !== 1 || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1) {
            return false;
        }
        $parts = parse_url($url);
        if (! is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || strtolower((string) ($parts['host'] ?? '')) !== self::host($region)
            || isset($parts['port']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return false;
        }
        if (! $certificate) {
            return true;
        }

        return ! isset($parts['query']) && preg_match('#^/[A-Za-z0-9._-]{1,200}\.pem$#', (string) ($parts['path'] ?? '')) === 1;
    }

    /** @return list<string>|null the signed fields in Amazon's order, or null for a type the site does not know */
    private function signedNames(): ?array
    {
        return match ($this->type()) {
            self::NOTIFICATION => ['Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type'],
            self::SUBSCRIBE, self::UNSUBSCRIBE => ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'],
            default => null,
        };
    }
}

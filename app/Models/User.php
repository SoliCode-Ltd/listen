<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Http\Middleware\CaptureAdClickId;
use App\Services\Acquisition\VisitSources;
use App\Services\PlanAccessService;
use App\Services\Sharing\VoiceShares;
use App\Support\MailboxKey;
use App\Support\PixelSignUp;
use Database\Factories\UserFactory;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Cashier\Billable;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;

class User extends Authenticatable implements FilamentUser, HasAppAuthentication, HasAppAuthenticationRecovery, OAuthenticatable
{
    /** @use HasFactory<UserFactory> */
    use Billable, HasApiTokens, HasFactory, Notifiable;

    protected static function booted(): void
    {
        // The inbox the address reaches (App\Support\MailboxKey), kept with it, so the free
        // demo counts jane.doe+2@gmail.com and janedoe@gmail.com as one person. Only once
        // the column exists, and only when the address itself was loaded.
        static::saving(static function (self $user): void {
            $attributes = $user->getAttributes();
            $needsKey = $user->isDirty('email') || ($attributes[MailboxKey::COLUMN] ?? null) === null;
            if (! array_key_exists('email', $attributes) || ! $needsKey || ! MailboxKey::available()) {
                return;
            }
            $key = MailboxKey::for($attributes['email']);
            if ($key !== ($attributes[MailboxKey::COLUMN] ?? null)) {
                $user->setAttribute(MailboxKey::COLUMN, $key);
            }
        });

        static::created(static function (self $user): void {
            try {
                app(PlanAccessService::class)->ensureFreePlanForUser($user);
            } catch (\Throwable $e) {
                Log::warning('Failed to auto-assign free plan for new user.', [
                    'user_id' => $user->id,
                    'exception_class' => get_class($e),
                    'exception_message' => $e->getMessage(),
                ]);
            }

            // How the member found the site, when they made the account themselves (every way of
            // signing up passes here: email, Google, Apple, phone, the app). Never fails the sign-up.
            app(VisitSources::class)->recordSignUp($user);

            // Made after opening a shared voice's link: its page among the visits kept above (only where
            // the visitor may be followed; read from this request, whose cookie is still there).
            try {
                $request = request();
                if ($request->route() !== null && ! Auth::guard('web')->check() && CaptureAdClickId::mayTrack($request)) {
                    $token = VoiceShares::tokenFromVisits(app(VisitSources::class)->read($request));
                    if ($token !== null) {
                        app(VoiceShares::class)->signedUp($token, $user);
                    }
                }
            } catch (\Throwable) {
                // Counting never stands in the way of an account.
            }

            // Remembered for its first page in a browser, where an ad network's pixel is told of the sign-up once.
            rescue(fn () => PixelSignUp::joined($user), null, false);
        });
    }

    /**
     * The attributes that are mass assignable.
     *
     * The admin flag, blocking and the multi-account whitelist are left out on
     * purpose, so no form or request can ever set them: code that changes them
     * does it with forceFill (BlockedUserService, the admin user form).
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'phone_number',
        'phone_verified_at',
        'firebase_uid',
        'auth_provider',
        'google_id',
        'google_avatar',
        'registration_ip',
        'last_login_ip',
        'registration_device_id',
        'last_seen_device_id',
        'api_key_hash',
        'api_key_last4',
        'api_key_created_at',
        'subscription_status_checked_at',
        'email_verified_at',
        'free_monthly_chars',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'api_key_hash',
        'apple_refresh_token',
        // The admin's authenticator app (App\Support\Admin\AdminAuthenticator): never in any output.
        'app_authentication_secret',
        'app_authentication_recovery_codes',
        'app_authentication_failures',
        'app_authentication_failures_total',
        'app_authentication_failed_at',
        'app_authentication_enrol_code',
        'app_authentication_enrol_expires_at',
    ];

    /** The longest picture address kept, once the column takes long ones (its migration); 255 until then. */
    public const AVATAR_MAX = 2048;

    public const AVATAR_LIMIT_CACHE = 'users.google_avatar.limit';

    /**
     * The member's Google picture: an address Google gives, which can be far
     * longer than most. One the column cannot hold is left out (the member
     * gets their initial) instead of failing the sign-up.
     */
    protected function googleAvatar(): Attribute
    {
        return Attribute::make(set: static fn (mixed $value): ?string => self::avatarThatFits($value));
    }

    /** The address as it can be stored, or null when it is empty or too long for the column. */
    public static function avatarThatFits(mixed $value): ?string
    {
        if (! is_string($value) || ($value = trim($value)) === '') {
            return null;
        }

        return mb_strlen($value) <= self::avatarLimit() ? $value : null;
    }

    /** What the column holds on this server: read once a day, and again when its migration runs. */
    private static function avatarLimit(): int
    {
        try {
            return (int) Cache::remember(self::AVATAR_LIMIT_CACHE, now()->addDay(), static function (): int {
                $type = strtolower((string) Schema::getColumnType('users', 'google_avatar'));

                return str_contains($type, 'text') ? self::AVATAR_MAX : 255;
            });
        } catch (\Throwable) {
            return 255;
        }
    }

    public function planSubscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    /**
     * The newest active plan subscription (the highest id with status active),
     * as Admin → Users shows it: loaded for a whole page of members at once.
     */
    public function latestActiveSubscription(): HasOne
    {
        return $this->hasOne(Subscription::class)->ofMany(['id' => 'max'], fn ($query) => $query->where('status', 'active'));
    }

    /** Every payment the member made (App\Services\Billing\PaymentLedger). */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function usageCounters(): HasMany
    {
        return $this->hasMany(UsageCounter::class);
    }

    public function demoVoiceGenerations(): HasMany
    {
        return $this->hasMany(DemoVoiceGeneration::class);
    }

    public function referralProfile(): HasOne
    {
        return $this->hasOne(UserReferralProfile::class);
    }

    /** How the member found the site, kept when they signed up (App\Services\Acquisition\VisitSources). */
    public function memberSource(): HasOne
    {
        return $this->hasOne(MemberSource::class);
    }

    public function referralsMade(): HasMany
    {
        return $this->hasMany(ReferralConversion::class, 'referrer_user_id');
    }

    public function demoRewardTransactions(): HasMany
    {
        return $this->hasMany(DemoRewardTransaction::class);
    }

    public function featureGrants(): HasMany
    {
        return $this->hasMany(UserFeatureGrant::class);
    }

    public function clonedVoices(): HasMany
    {
        return $this->hasMany(ClonedVoice::class);
    }

    public function readyClonedVoices(): HasMany
    {
        return $this->hasMany(ClonedVoice::class)->ready();
    }

    public function designedVoices(): HasMany
    {
        return $this->hasMany(DesignedVoice::class);
    }

    /** Listen Agents: the voice agents this member set up for their business. */
    public function agents(): HasMany
    {
        return $this->hasMany(Agent::class);
    }

    /** Keys for the developer API (/v1), separate from the extension key above. */
    public function apiKeys(): HasMany
    {
        return $this->hasMany(ApiKey::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'password' => 'hashed',
            'api_key_created_at' => 'datetime',
            'subscription_status_checked_at' => 'datetime',
            'ads_click_at' => 'datetime',
            // Where the member came from at checkout, for the ChatGPT Ads server event (ChatGptAdsConversions).
            'chatgpt_ads_context' => 'array',
            'is_admin' => 'boolean',
            'is_blocked' => 'boolean',
            'blocked_at' => 'datetime',
            'paid_welcome_sent_at' => 'datetime',
            'free_monthly_chars' => 'boolean',
            'favorite_voices' => 'array',
            // Lets the site tell Apple to forget the member's link (App\Services\Auth\AppleSignIn).
            'apple_refresh_token' => 'encrypted',
            // The admin's authenticator app: its secret, and the recovery codes (as hashes).
            'app_authentication_secret' => 'encrypted',
            'app_authentication_recovery_codes' => 'encrypted:array',
            'app_authentication_failures' => 'integer',
            'app_authentication_failures_total' => 'integer',
            'app_authentication_failed_at' => 'datetime',
            'app_authentication_enrol_expires_at' => 'datetime',
        ];
    }

    /**
     * The secret of the admin's authenticator app (App\Support\Admin\AdminAuthenticator), or
     * null when none is set up yet (and for every member).
     */
    public function getAppAuthenticationSecret(): ?string
    {
        $secret = $this->getAttribute('app_authentication_secret');

        return is_string($secret) && $secret !== '' ? $secret : null;
    }

    public function saveAppAuthenticationSecret(#[\SensitiveParameter] ?string $secret): void
    {
        $this->forceFill(['app_authentication_secret' => $secret])->save();
    }

    /** The name the authenticator app shows beside the codes: the admin's email (or phone). */
    public function getAppAuthenticationHolderName(): string
    {
        return $this->displayContact();
    }

    /**
     * The recovery codes still unused, as hashes (each works once).
     *
     * @return ?array<string>
     */
    public function getAppAuthenticationRecoveryCodes(): ?array
    {
        $codes = $this->getAttribute('app_authentication_recovery_codes');

        return is_array($codes) ? array_values(array_filter($codes, 'is_string')) : null;
    }

    /**
     * @param  ?array<string>  $codes
     */
    public function saveAppAuthenticationRecoveryCodes(#[\SensitiveParameter] ?array $codes): void
    {
        $this->forceFill(['app_authentication_recovery_codes' => $codes])->save();
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return $this->is_admin === true && ! $this->isBlocked();
    }

    public function blockedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'blocked_by');
    }

    public function isBlocked(): bool
    {
        return (bool) $this->is_blocked;
    }

    public function isPhoneUser(): bool
    {
        return $this->auth_provider === 'phone';
    }

    /**
     * Display-friendly contact info: phone number for phone users, email otherwise.
     */
    public function displayContact(): string
    {
        if ($this->isPhoneUser() && filled($this->phone_number)) {
            return $this->phone_number;
        }

        return $this->email;
    }

    public static function hashApiKey(string $plainTextKey): string
    {
        return hash('sha256', $plainTextKey);
    }

    public function issueApiKey(): string
    {
        $plain = 'lk_live_'.Str::random(48);
        $this->forceFill([
            'api_key_hash' => self::hashApiKey($plain),
            'api_key_last4' => substr($plain, -4),
            'api_key_created_at' => now(),
        ])->save();

        return $plain;
    }

    public function revokeApiKey(): void
    {
        $this->forceFill([
            'api_key_hash' => null,
            'api_key_last4' => null,
            'api_key_created_at' => null,
        ])->save();
    }

    /** The member's "Did this sound right?" ratings, one per voice they rated. Content → Voice ratings. */
    public function voiceRatings(): HasMany
    {
        return $this->hasMany(VoiceRating::class);
    }
}

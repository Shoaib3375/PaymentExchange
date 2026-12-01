<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Activitylog\Support\LogOptions;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasRoles, LogsActivity, Notifiable;

    protected $fillable = [
        'name',
        'username',
        'email',
        'phone',
        'phone_verified_at',
        'password',
        'country',
        'address',
        'avatar_path',
        'status',
        'account_type',
        'kyc_status',
        'two_factor_secret',
        'two_factor_enabled_at',
        'referred_by',
        'referral_code',
        'email_verified_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'two_factor_enabled_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_admin' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (User $user) {
            if (empty($user->referral_code)) {
                $base = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $user->username ?: 'USER'));
                if (strlen($base) < 3) {
                    $base = 'USER';
                }
                $code = substr($base, 0, 6) . rand(1000, 9999);
                while (static::where('referral_code', $code)->exists()) {
                    $code = substr($base, 0, 5) . rand(10000, 99999);
                }
                $user->referral_code = $code;
            }
        });
    }

    public function getActivitylogOptions(): LogOptions
    {
        // Allow-list (H8): no credentials, contact details or names reach the activity log.
        return LogOptions::defaults()
            ->logOnly(['status', 'account_type', 'kyc_status', 'email_verified_at', 'phone_verified_at', 'two_factor_enabled_at', 'referred_by'])
            ->logOnlyDirty();
    }

    public function wallets(): HasMany
    {
        return $this->hasMany(Wallet::class);
    }

    public function exchangeRequests(): HasMany
    {
        return $this->hasMany(ExchangeRequest::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function kycDocuments(): HasMany
    {
        return $this->hasMany(KycDocument::class);
    }

    public function supportTickets(): HasMany
    {
        return $this->hasMany(SupportTicket::class);
    }

    public function userNotifications(): HasMany
    {
        return $this->hasMany(UserNotification::class);
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(UserSession::class);
    }

    public function referrer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referred_by');
    }

    public function referrals(): HasMany
    {
        return $this->hasMany(User::class, 'referred_by');
    }

    public function referralRewards(): HasMany
    {
        return $this->hasMany(ReferralReward::class, 'referrer_id');
    }

    public function getReferralLinkAttribute(): string
    {
        $frontendUrl = config('app.frontend_url', config('app.url', 'http://localhost:3000'));
        return rtrim($frontendUrl, '/') . '/auth?ref=' . ($this->referral_code ?: $this->username);
    }

    public function subscriptionOrders(): HasMany
    {
        return $this->hasMany(SubscriptionOrder::class);
    }

    public function depositRequests(): HasMany
    {
        return $this->hasMany(DepositRequest::class);
    }

    public function withdrawRequests(): HasMany
    {
        return $this->hasMany(WithdrawRequest::class);
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function twoFactor(): HasOne
    {
        return $this->hasOne(UserTwoFactor::class);
    }

    /**
     * Override the password reset notification to use our branded email.
     */
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new \App\Notifications\ResetPasswordNotification($token));
    }

    /**
     * Override Laravel's default email verification notification.
     *
     * Flow: email link → API verification route → verifies → redirects to frontend.
     * The signed URL must point to the API (APP_URL) so Laravel can verify the
     * signature. The AuthController::verifyEmail() then redirects to FRONTEND_URL.
     */
    public function sendEmailVerificationNotification(): void
    {
        $verificationUrl = \Illuminate\Support\Facades\URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            ['id' => $this->getKey(), 'hash' => sha1($this->getEmailForVerification())]
        );

        \Illuminate\Support\Facades\Mail::to($this->email)->queue(
            new \App\Mail\VerifyEmailMail($this, $verificationUrl)
        );
    }
}

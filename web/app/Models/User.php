<?php

namespace App\Models;

use App\Notifications\ResetPasswordQueued;
use App\Notifications\VerifyEmailQueued;
use App\Support\RequestMemo;
use App\Tenancy\TenantRole;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * @property string|null $email null for a person who signs in without one (a phone number, Google or Microsoft); never ''
 * @property string|null $password null for a person who has no password (the hash otherwise)
 * @property Carbon|null $demo_expires_at set only on accounts the old public demo made (App\Sandbox\DemoCleanup finds them); null for every real account
 * @property string|null $phone the person's own phone, as they typed it on their profile
 * @property string|null $phone_e164 the phone a text-message code proved, in international form (+966501234567); one person per number
 * @property Carbon|null $phone_verified_at when that code was confirmed; set and cleared together with phone_e164
 * @property Carbon|null $trusted_devices_reset_at the last "forget trusted devices"; browsers remembered before ask again
 */
// platform_role and status are deliberately not fillable: no request payload can ever set them.
#[Fillable(['name', 'email', 'password', 'locale'])]
#[Hidden(['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasUuids, Notifiable, TwoFactorAuthenticatable;

    /** Platform staff who may open /admin (and must have two-factor authentication to do so). */
    public const ADMIN_ROLES = ['admin', 'super_admin'];

    protected $attributes = [
        'locale' => 'en',
        'status' => 'active',
    ];

    /** @return BelongsToMany<Tenant, $this> */
    public function tenants(): BelongsToMany
    {
        return $this->belongsToMany(Tenant::class, 'tenant_users')->withPivot('role')->withTimestamps();
    }

    /**
     * The workspace this person works in: the one they chose (only the admin test tools choose), if they still
     * belong to it and it is not suspended; otherwise their oldest membership that is not suspended. A test
     * workspace is only ever entered on purpose, never picked by default.
     */
    public function primaryTenant(): ?Tenant
    {
        $active = $this->tenants()->where('tenants.status', 'active');

        if ($this->current_tenant_id !== null) {
            $chosen = (clone $active)->where('tenants.id', $this->current_tenant_id)->first();

            if ($chosen !== null) {
                return $chosen;
            }
        }

        return $active->where('tenants.is_test', false)
            ->orderBy('tenant_users.created_at')->orderBy('tenants.id')->first();
    }

    /**
     * This person's sign-in history, newest first (see App\Auth\SignInRecorder). It is theirs, not a workspace's, so
     * it is the same wherever they sign in. Rows are removed by the retention command and with the person.
     *
     * @return HasMany<SignInEvent, $this>
     */
    public function signInEvents(): HasMany
    {
        // The id breaks a tie between two sign-ins in the same second, so a page of "the last 20" is stable.
        return $this->hasMany(SignInEvent::class)->latest('created_at')->latest('id');
    }

    /** This person's role in one workspace, or null if they are not a member. */
    /** @return HasOne<UserPhoto, $this> */
    public function photo(): HasOne
    {
        return $this->hasOne(UserPhoto::class);
    }

    public function roleIn(string $tenantId): ?TenantRole
    {
        // Asked many times on a page: read once per request, forgotten on any change (App\Support\RequestMemo).
        $role = app(RequestMemo::class)->remember('roles', $this->id.'|'.$tenantId,
            fn () => DB::table('tenant_users')->where(['user_id' => $this->id, 'tenant_id' => $tenantId])->value('role'));

        return is_string($role) ? TenantRole::tryFrom($role) : null;
    }

    public function isPlatformAdmin(): bool
    {
        return in_array($this->platform_role, self::ADMIN_ROLES, true);
    }

    /**
     * May this person use two-factor at all? The admin team never does (owner's decision, 28 Oct 2026): the console and
     * every sign-in open with the password alone, and nothing about two-factor is offered to them. Business owners keep
     * it as an option. A key an admin once set up stays in the database, ignored, so nothing is lost if this changes.
     */
    public function mayUseTwoFactor(): bool
    {
        return ! $this->isPlatformAdmin();
    }

    /** Does signing in need a code from this person? Always no for the admin team, whatever is stored. */
    public function hasConfirmedTwoFactor(): bool
    {
        return $this->mayUseTwoFactor() && $this->two_factor_secret !== null && $this->two_factor_confirmed_at !== null;
    }

    /**
     * Suspended itself, or a member only of suspended workspaces. Platform staff belong to no workspace
     * and are only affected by their own status.
     */
    public function isSuspended(): bool
    {
        if ($this->status === 'suspended') {
            return true;
        }

        $workspaces = $this->tenants()->pluck('tenants.status');

        return $workspaces->isNotEmpty() && $workspaces->every(fn (string $status) => $status === 'suspended');
    }

    /**
     * The ways this person has signed in with another service (Google, Microsoft), at most one per provider.
     * Removed with the person.
     *
     * @return HasMany<UserIdentity, $this>
     */
    public function identities(): HasMany
    {
        return $this->hasMany(UserIdentity::class);
    }

    /**
     * The phones and tablets this person is signed in on: the tokens the app was given when it signed in. An access
     * token made on purpose for an integration (see Api\V1\TokenController) is not one of them, so ending these leaves
     * it alone. "Sign out everywhere" and a password reset both end exactly these.
     *
     * @return MorphMany<PersonalAccessToken, $this>
     */
    public function appTokens(): MorphMany
    {
        return $this->tokens()->where('abilities', 'like', '%"app"%');
    }

    /** Does this person have a password at all? A person who signs in with a phone code or another service may not. */
    public function hasPassword(): bool
    {
        return $this->password !== null && $this->password !== '';
    }

    /** Does this person have an e-mail address? A blank one is stored as null, so null is the only "none". */
    public function hasEmail(): bool
    {
        return $this->email !== null;
    }

    /** Has a text-message code proved the phone number on this account? The number alone, typed on a profile, proves nothing. */
    public function hasVerifiedPhone(): bool
    {
        return $this->phone_e164 !== null && $this->phone_verified_at !== null;
    }

    /** How to point at this person on a screen: the e-mail, else the phone they gave, else nothing. */
    public function contactLine(): string
    {
        foreach ([$this->email, $this->phone] as $line) {
            if (is_string($line) && trim($line) !== '') {
                return $line;
            }
        }

        return '';
    }

    /** An address that does not exist cannot be verified, whatever email_verified_at says. */
    public function hasVerifiedEmail(): bool
    {
        return $this->email !== null && $this->email_verified_at !== null;
    }

    // Both emails are queued: a request's duration never reveals whether an account exists (password reset),
    // and a slow or failing mail server neither slows the page nor loses the message (the queue retries).
    // A person with no e-mail has nowhere to receive either, so nothing is sent or queued for them.
    public function sendPasswordResetNotification($token): void
    {
        if ($this->email === null) {
            return;
        }

        $this->notify(new ResetPasswordQueued($token));
    }

    public function sendEmailVerificationNotification(): void
    {
        if ($this->email === null) {
            return;
        }

        $this->notify(new VerifyEmailQueued);
    }

    /**
     * The address is kept trimmed and lower-cased; a blank one (or none) is stored as null, never as ''.
     *
     * @return Attribute<string|null, string|null>
     */
    protected function email(): Attribute
    {
        return Attribute::set(function (?string $value): ?string {
            $address = mb_strtolower(trim((string) $value));

            return $address === '' ? null : $address;
        });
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
            'demo_expires_at' => 'datetime',
            'two_factor_confirmed_at' => 'datetime',
            'trusted_devices_reset_at' => 'datetime',
            'password' => 'hashed',
        ];
    }
}

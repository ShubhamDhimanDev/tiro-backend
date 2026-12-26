<?php

namespace App\Models;

use App\Policies\BookingPolicy;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable implements MustVerifyEmail, OAuthenticatable, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasRoles, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /**
     * Staff roles and permissions all live on the `web` guard. Pinned because
     * spatie/laravel-permission otherwise follows the request's guard, and
     * the Claude connector authenticates staff through `api`.
     */
    protected string $guard_name = 'web';

    /**
     * Get the technician roster row this staff login is scoped to, if this
     * user is a provisioned technician login â€” see
     * docs/architecture/07-admin-auth-permissions.md Â§5 and
     * {@see BookingPolicy}.
     *
     * @return HasOne<Technician, $this>
     */
    public function technician(): HasOne
    {
        return $this->hasOne(Technician::class);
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
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }

    /**
     * A confirmed TOTP secret or a registered passkey both satisfy the 2FA
     * requirement — a passkey is treated as equivalent to, not additional
     * to, TOTP (see 07-admin-auth-permissions.md §4).
     */
    public function hasSatisfiedTwoFactor(): bool
    {
        return $this->two_factor_confirmed_at !== null || $this->passkeys()->exists();
    }
}

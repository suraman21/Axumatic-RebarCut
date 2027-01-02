<?php

declare(strict_types=1);

namespace App\Models;

use App\Auth\Uuid;
use App\Passport\BinaryUuidBuilder;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;
use UnexpectedValueException;

/**
 * Laravel authentication model for the existing RebarCut users table.
 *
 * The database keeps BINARY(16) UUIDs. Laravel sessions and Passport token
 * subjects use the canonical 36-character UUID instead. LegacyUserProvider
 * converts identifiers back to bytes for database queries.
 */
class User extends Authenticatable implements OAuthenticatable
{
    use HasApiTokens, Notifiable;

    protected $table = 'users';

    protected $primaryKey = 'id';

    public $incrementing = false;

    protected $keyType = 'string';

    /** Only registration-safe fields are mass assignable; roles are never client-controlled. */
    protected $fillable = ['first_name', 'last_name', 'email', 'password'];

    protected $hidden = ['password_hash'];

    protected $casts = [
        'email_verified_at' => 'datetime',
    ];

    protected $attributes = ['role' => 'member'];

    /** Map Laravel's password API to the existing password_hash column. */
    protected $authPasswordName = 'password_hash';

    /** The existing schema has no remember_token column; remember-me is disabled. */
    protected $rememberTokenName = '';

    /** Never read or write a nonexistent remember-token attribute. */
    public function getRememberToken()
    {
        return null;
    }

    public function setRememberToken($value)
    {
        // Fortify's reset completion calls this hook. Keeping it a no-op avoids
        // adding a remember_token column or issuing an unusable recaller cookie.
    }

    public function hasVerifiedEmail(): bool
    {
        $verifiedAt = $this->getAttribute('email_verified_at');

        return $verifiedAt !== null && $verifiedAt !== '';
    }

    protected static function booted(): void
    {
        static::creating(static function (User $user): void {
            if ($user->getAttribute('id') === null || $user->getAttribute('id') === '') {
                $user->setAttribute('id', Uuid::v4());
            }
        });
    }

    /**
     * Use the same binary-UUID binding rules for user lookups as for Passport.
     * The explicit id mode is important: User::find($canonicalUuid) must query
     * users.id as bytes without changing token or client primary keys.
     */
    public function newEloquentBuilder($query)
    {
        return new BinaryUuidBuilder($query, ['id', 'user_id']);
    }

    /** @return string|null canonical internal UUID, never a binary database value */
    public function getAuthIdentifier()
    {
        $value = $this->getAttribute('id');

        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value)) {
            throw new UnexpectedValueException('The user identifier must be a string.');
        }
        // Check the raw database representation first. Binary UUID bytes can
        // contain whitespace and must never be trimmed or regex-validated.
        if (strlen($value) === 16) {
            return Uuid::fromBytes($value);
        }
        if (Uuid::isValid($value)) {
            return Uuid::normalize($value);
        }

        throw new UnexpectedValueException('The user identifier is not a valid RebarCut UUID.');
    }

    public function getUuidAttribute(): ?string
    {
        return $this->getAuthIdentifier();
    }

    public function setIdAttribute(mixed $value): void
    {
        if ($value === null || $value === '') {
            $this->attributes['id'] = $value;
            return;
        }
        if (!is_string($value)) {
            throw new InvalidArgumentException('A RebarCut user ID must be a UUID string or 16 bytes.');
        }
        if (strlen($value) === 16) {
            $this->attributes['id'] = $value;
            return;
        }
        if (!Uuid::isValid($value)) {
            throw new InvalidArgumentException('Invalid RebarCut user UUID.');
        }

        $this->attributes['id'] = Uuid::toBytes($value);
    }

    public function setEmailAttribute(mixed $value): void
    {
        if ($value === null) {
            $this->attributes['email'] = null;
            return;
        }
        if (!is_string($value) && !is_numeric($value)) {
            throw new InvalidArgumentException('An email address must be a string or null.');
        }

        $email = strtolower(trim((string) $value));
        $this->attributes['email'] = $email === '' ? null : $email;
    }

    /** Accept plain passwords or an already hashed value from Laravel's auth services. */
    public function setPasswordAttribute(mixed $value): void
    {
        if ($value === null || $value === '') {
            $this->attributes['password_hash'] = null;
            return;
        }
        if (!is_string($value) && !is_numeric($value)) {
            throw new InvalidArgumentException('A password must be a string or null.');
        }

        $value = (string) $value;
        $info = password_get_info($value);
        $algorithm = $info['algo'] ?? null;
        $algoName = $info['algoName'] ?? 'unknown';
        $isHash = ($algorithm !== null && $algorithm !== 0 && $algorithm !== 'unknown' && $algorithm !== '')
            || ($algoName !== 'unknown' && $algoName !== '');

        $this->attributes['password_hash'] = $isHash ? $value : Hash::make($value);
    }

    /** Passport 13 only auto-detects the standard `eloquent` provider driver. */
    public function getProviderName(): string
    {
        return config('auth.guards.api.provider', 'users');
    }

    /** Never expose a binary UUID or password hash through model serialization. */
    public function attributesToArray()
    {
        $attributes = parent::attributesToArray();
        if (array_key_exists('id', $attributes)) {
            $attributes['id'] = $this->getAuthIdentifier();
        }

        return $attributes;
    }
}

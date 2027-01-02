<?php

declare(strict_types=1);

namespace App\Auth\Otp;

use App\Auth\Uuid;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Issues and consumes single-use, expiring email challenges. */
final class OtpService
{
    public const SIGNUP = 'email_signup';
    public const PASSWORD_RESET = 'password_reset';

    public function issue(User $user, string $purpose): string
    {
        $this->assertPurpose($purpose);
        if ($purpose === self::PASSWORD_RESET && !$user->hasVerifiedEmail()) {
            throw new InvalidArgumentException('Password reset requires a verified email address.');
        }
        $email = $this->email($user);
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $now = now();
        $values = [
            'user_id' => $this->userBytes($user),
            'purpose' => $purpose,
            'email' => $email,
            'code_hash' => $this->hash($purpose, $code),
            'expires_at' => $now->copy()->addMinutes((int) config('auth.otp.ttl_minutes', 10)),
            'consumed_at' => null,
            'created_at' => $now,
        ];

        // The composite primary key makes resend an atomic replace, including
        // on MariaDB. No plaintext code or reusable token enters the table.
        DB::table('email_otps')->upsert(
            [$values],
            ['user_id', 'purpose'],
            ['email', 'code_hash', 'expires_at', 'consumed_at', 'created_at'],
        );

        return $code;
    }

    /** Consume a challenge only once, after checking purpose, email and expiry. */
    public function consume(User $user, string $purpose, string $code): bool
    {
        $this->assertPurpose($purpose);
        if (preg_match('/^\d{6}$/', $code) !== 1) {
            return false;
        }

        return DB::transaction(function () use ($user, $purpose, $code): bool {
            $query = DB::table('email_otps')
                ->where('user_id', $this->userBytes($user))
                ->where('purpose', $purpose);
            $record = (clone $query)->lockForUpdate()->first();

            if ($record === null || $record->consumed_at !== null) {
                return false;
            }
            if (!hash_equals(strtolower((string) $record->email), $this->email($user))) {
                return false;
            }
            if (Carbon::parse((string) $record->expires_at)->lessThanOrEqualTo(now())) {
                return false;
            }
            if (!hash_equals((string) $record->code_hash, $this->hash($purpose, $code))) {
                return false;
            }

            // The conditional update is the replay guard even if two requests
            // read the row before either one commits.
            $updated = $query->whereNull('consumed_at')->update(['consumed_at' => now()]);

            return $updated === 1;
        });
    }

    private function hash(string $purpose, string $code): string
    {
        $key = (string) config('app.key', '');
        if ($key === '') {
            throw new InvalidArgumentException('APP_KEY must be configured before using email OTPs.');
        }

        return hash_hmac('sha256', $purpose.'|'.$code, $key);
    }

    private function email(User $user): string
    {
        $email = $user->getAttribute('email');
        if (!is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('A valid email address is required for OTP delivery.');
        }

        return strtolower($email);
    }

    private function userBytes(User $user): string
    {
        $id = $user->getAuthIdentifier();
        if (!is_string($id)) {
            throw new InvalidArgumentException('The OTP user has no internal identifier.');
        }

        return Uuid::toBytes($id);
    }

    private function assertPurpose(string $purpose): void
    {
        if (!in_array($purpose, [self::SIGNUP, self::PASSWORD_RESET], true)) {
            throw new InvalidArgumentException('Unsupported OTP purpose.');
        }
    }
}

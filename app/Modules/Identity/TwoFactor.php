<?php

namespace App\Modules\Identity;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\DomainRuleViolation;
use App\Modules\Identity\Enums\UserType;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Notifications\TwoFactorChanged;
use App\Modules\Platform\Models\PlatformAdmin;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Codes of an authenticator app (RFC 6238: SHA-1, 6 digits, 30 seconds) as the second step of a sign-in.
 * Each code opens an account once, also while it is still shown on the phone.
 */
class TwoFactor
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    private const SECONDS = 30;

    private const RECOVERY_CODES = 8;

    public function __construct(private readonly AuditLogger $audit) {}

    /** Riders sign in on a phone that is theirs alone, and work with gloves on. */
    public static function isFor(User|PlatformAdmin $account): bool
    {
        return $account instanceof PlatformAdmin || in_array($account->type, [UserType::Staff, UserType::Merchant, UserType::Customer], true);
    }

    public static function isOn(User|PlatformAdmin $account): bool
    {
        return $account->two_factor_at !== null;
    }

    /** A new secret, which counts only once a code of it was entered. */
    public function begin(User|PlatformAdmin $account): string
    {
        if (self::isOn($account) || ! self::isFor($account)) {
            throw new DomainRuleViolation(__('Two-factor sign-in is on already.'));
        }

        $secret = '';

        foreach (str_split(random_bytes(32)) as $byte) {
            $secret .= self::ALPHABET[ord($byte) & 31];
        }

        $account->forceFill(['two_factor_secret' => $secret])->save();

        return $secret;
    }

    /** What the QR code says. */
    public static function address(string $secret, string $email, string $issuer): string
    {
        $issuer = str_replace(':', ' ', $issuer);

        return 'otpauth://totp/'.rawurlencode("{$issuer}:{$email}").'?'.http_build_query(['secret' => $secret, 'issuer' => $issuer, 'algorithm' => 'SHA1', 'digits' => 6, 'period' => self::SECONDS], '', '&', PHP_QUERY_RFC3986);
    }

    /** @return list<string>|null recovery codes, shown this once; null when the code is wrong */
    public function confirm(User|PlatformAdmin $account, string $code): ?array
    {
        return DB::transaction(function () use ($account, $code) {
            $account = $this->locked($account);

            if (self::isOn($account) || $account->two_factor_secret === null || ! $this->useCode($account, $code)) {
                return null;
            }

            $codes = $this->freshCodes($account);
            $account->forceFill(['two_factor_at' => now()])->save();
            $this->tell($account, 'on', 'auth.two_factor_on', 'Switched on two-factor sign-in');

            return $codes;
        });
    }

    /** Checks a code of the app, or uses up a recovery code. */
    public function passes(User|PlatformAdmin $account, string $code): bool
    {
        return DB::transaction(function () use ($account, $code) {
            $account = $this->locked($account);

            if (! self::isOn($account)) {
                return false;
            }

            if ($this->useCode($account, $code)) {
                return true;
            }

            $hash = $this->hash($code);
            $left = array_values(array_filter((array) $account->two_factor_codes, fn (string $h) => ! hash_equals($h, $hash)));

            if (count($left) === count((array) $account->two_factor_codes)) {
                return false;
            }

            $account->forceFill(['two_factor_codes' => $left])->save();
            $this->tell($account, 'recovery', 'auth.recovery_code_used', 'Signed in with a recovery code', ['left' => count($left)]);

            return true;
        });
    }

    /** @return list<string> */
    public function newCodes(User|PlatformAdmin $account): array
    {
        return DB::transaction(function () use ($account) {
            $account = $this->locked($account);

            if (! self::isOn($account)) {
                throw new DomainRuleViolation(__('Two-factor sign-in is off.'));
            }

            $codes = $this->freshCodes($account);
            $account->save();
            $this->audit->record('auth.recovery_codes', 'Made new recovery codes', $account);

            return $codes;
        });
    }

    /** By the person, or by somebody who may: a phone gets lost. */
    public function off(User|PlatformAdmin $account, bool $byPerson): void
    {
        DB::transaction(function () use ($account, $byPerson) {
            $account = $this->locked($account);

            if (! self::isOn($account)) {
                throw new DomainRuleViolation(__('Two-factor sign-in is off.'));
            }

            $account->forceFill(['two_factor_secret' => null, 'two_factor_codes' => null, 'two_factor_at' => null, 'two_factor_step' => null])->save();
            $this->tell($account, $byPerson ? 'off' : 'reset', $byPerson ? 'auth.two_factor_off' : 'user.two_factor_reset', $byPerson ? 'Switched off two-factor sign-in' : "Reset the two-factor sign-in of {$account->name}");
        });
    }

    /** The code of one moment. Public for the tests and for nobody else. */
    public static function codeAt(string $secret, int $step): string
    {
        $bits = '';

        foreach (str_split($secret) as $letter) {
            $bits .= str_pad(decbin((int) strpos(self::ALPHABET, $letter)), 5, '0', STR_PAD_LEFT);
        }

        $key = implode('', array_map(fn (string $byte) => chr((int) bindec($byte)), array_filter(str_split($bits, 8), fn (string $b) => strlen($b) === 8)));
        $hash = hash_hmac('sha1', pack('J', $step), $key, true);
        $offset = ord($hash[19]) & 15;

        return str_pad((string) (((unpack('N', substr($hash, $offset, 4))[1] ?? 0) & 0x7FFFFFFF) % 1_000_000), 6, '0', STR_PAD_LEFT);
    }

    public static function step(): int
    {
        return intdiv((int) now()->timestamp, self::SECONDS);
    }

    private function useCode(User|PlatformAdmin $account, string $code): bool
    {
        $code = (string) preg_replace('/\s+/', '', $code);
        $now = self::step();

        // Clocks of phones are a little off, so the code before and the next one count too.
        foreach ([$now, $now - 1, $now + 1] as $step) {
            if ($step > (int) $account->two_factor_step && hash_equals(self::codeAt((string) $account->two_factor_secret, $step), $code)) {
                $account->forceFill(['two_factor_step' => $step])->save();

                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private function freshCodes(User|PlatformAdmin $account): array
    {
        $codes = array_map(fn () => Str::lower(Str::password(5, symbols: false).'-'.Str::password(5, symbols: false)), range(1, self::RECOVERY_CODES));
        $account->forceFill(['two_factor_codes' => array_map($this->hash(...), $codes)]);

        return $codes;
    }

    private function hash(string $code): string
    {
        return hash_hmac('sha256', Str::lower((string) preg_replace('/\s+/', '', $code)), (string) config('app.key'));
    }

    private function locked(User|PlatformAdmin $account): User|PlatformAdmin
    {
        /** @var User|PlatformAdmin */
        return $account->newQuery()->whereKey($account->getKey())->lockForUpdate()->firstOrFail();
    }

    /** @param  array<string, mixed>  $new */
    private function tell(User|PlatformAdmin $account, string $what, string $action, string $words, array $new = []): void
    {
        $this->audit->record($action, $words, $account, [], $new, actor: in_array($what, ['on', 'recovery'], true) ? $account : null);
        $account->notify(new TwoFactorChanged($what));
    }
}

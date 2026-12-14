<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Codes à usage unique basés sur le temps (RFC 6238 : HMAC-SHA1, 6 chiffres, pas de 30 s),
 * compatibles Google Authenticator, Microsoft Authenticator, 2FAS, Aegis, Bitwarden…
 */
class TotpService
{
    public const PERIOD = 30;

    public const DIGITS = 6;

    /** Décalage d'horloge toléré, en pas de 30 s (avant / après). */
    private const WINDOW = 1;

    private const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** Secret de 160 bits encodé en base32 (format attendu par les applications). */
    public function generateSecret(): string
    {
        return $this->base32Encode(random_bytes(20));
    }

    public function provisioningUri(User $user, string $secret): string
    {
        $label = rawurlencode('KOFFRA:'.$user->email);

        return 'otpauth://totp/'.$label.'?'.http_build_query([
            'secret' => $secret,
            'issuer' => 'KOFFRA',
            'algorithm' => 'SHA1',
            'digits' => self::DIGITS,
            'period' => self::PERIOD,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** Code attendu pour un pas de temps donné. */
    public function codeAt(string $secret, int $step): string
    {
        $hash = hash_hmac('sha1', pack('J', $step), $this->base32Decode($secret), true);
        $offset = ord($hash[19]) & 0x0F;
        $value = ((ord($hash[$offset]) & 0x7F) << 24)
            | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8)
            | ord($hash[$offset + 3]);

        return str_pad((string) ($value % 10 ** self::DIGITS), self::DIGITS, '0', STR_PAD_LEFT);
    }

    public function currentStep(): int
    {
        return intdiv(now()->timestamp, self::PERIOD);
    }

    /**
     * Vérifie un code pour le secret du compte (actif ou en cours d'activation).
     * Anti-rejeu : un pas déjà accepté (ou antérieur) est refusé. Verrou sur la ligne du compte
     * pour que deux requêtes simultanées ne puissent pas consommer le même code.
     */
    public function verify(User $user, string $code): bool
    {
        if (! preg_match('/^[0-9]{'.self::DIGITS.'}$/', $code)) {
            return false;
        }

        return DB::transaction(function () use ($user, $code): bool {
            /** @var User $locked */
            $locked = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $secret = $locked->totp_secret;
            if (! is_string($secret) || $secret === '') {
                return false;
            }

            $now = $this->currentStep();
            for ($offset = -self::WINDOW; $offset <= self::WINDOW; $offset++) {
                $step = $now + $offset;
                if ($locked->totp_last_step !== null && $step <= $locked->totp_last_step) {
                    continue;
                }
                if (hash_equals($this->codeAt($secret, $step), $code)) {
                    $locked->forceFill(['totp_last_step' => $step])->save();
                    $user->setRawAttributes($locked->getAttributes(), true);

                    return true;
                }
            }

            return false;
        });
    }

    private function base32Encode(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::BASE32[bindec(str_pad($chunk, 5, '0'))];
        }

        return $out;
    }

    private function base32Decode(string $secret): string
    {
        $bits = '';
        foreach (str_split(strtoupper(rtrim($secret, '='))) as $char) {
            $index = strpos(self::BASE32, $char);
            if ($index === false) {
                continue;
            }
            $bits .= str_pad(decbin($index), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }

        return $out;
    }
}

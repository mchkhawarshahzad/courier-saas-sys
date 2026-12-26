<?php

namespace App\Modules\Operations;

use RuntimeException;

/**
 * Encrypts a file in pieces, so its size does not matter, and refuses one that was
 * changed or cut off by a single byte. (libsodium secretstream, XChaCha20-Poly1305)
 */
class Sealed
{
    private const PIECE = 1048576;

    private const SALT = SODIUM_CRYPTO_PWHASH_SALTBYTES;

    public static function seal(string $from, string $to, string $password): void
    {
        $salt = random_bytes(self::SALT);
        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push(self::key($password, $salt));
        [$in, $out] = self::open($from, $to);
        self::write($out, $salt.$header);
        $piece = (string) fread($in, self::PIECE);

        do {
            $next = (string) fread($in, self::PIECE);
            $last = $next === '';
            self::write($out, sodium_crypto_secretstream_xchacha20poly1305_push($state, $piece, '', $last ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE));
            $piece = $next;
        } while (! $last);

        fclose($in);
        fclose($out);
    }

    public static function unseal(string $from, string $to, string $password): void
    {
        [$in, $out] = self::open($from, $to);
        $salt = (string) stream_get_contents($in, self::SALT);
        $header = (string) stream_get_contents($in, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);

        if (strlen($salt.$header) !== self::SALT + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES) {
            throw new RuntimeException('The backup is too short to be one.');
        }

        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, self::key($password, $salt));
        $finished = false;

        while (($piece = (string) stream_get_contents($in, self::PIECE + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES)) !== '') {
            $plain = $finished ? false : sodium_crypto_secretstream_xchacha20poly1305_pull($state, $piece);

            if ($plain === false) {
                throw new RuntimeException('The backup cannot be read: the password is wrong or the file is damaged.');
            }

            self::write($out, $plain[0]);
            $finished = $plain[1] === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
        }

        if (! $finished) {
            throw new RuntimeException('The end of the backup is missing.');
        }

        fclose($in);
        fclose($out);
    }

    private static function key(string $password, string $salt): string
    {
        return sodium_crypto_pwhash(SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES, $password, $salt, SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE, SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
    }

    /** @return array{0: resource, 1: resource} */
    private static function open(string $from, string $to): array
    {
        $in = fopen($from, 'rb');
        $out = fopen($to, 'wb');

        if ($in === false || $out === false) {
            throw new RuntimeException('A temporary file could not be opened.');
        }

        return [$in, $out];
    }

    /** @param  resource  $out */
    private static function write($out, string $bytes): void
    {
        if (fwrite($out, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('The disk of the server is full.');
        }
    }
}

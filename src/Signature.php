<?php

declare(strict_types=1);

namespace Digitalku\Modules\Updater;

use SodiumException;

/**
 * Ed25519 release signatures (libsodium). The signed message is the zip's
 * sha256 hex digest, so the zip never has to be loaded into memory.
 * Keys are created and releases signed with tools/build/sign.php.
 */
final class Signature
{
    public static function verify(string $sha256, string $signature, string $publicKey): bool
    {
        $sig = base64_decode(trim($signature), true);
        $key = base64_decode(trim($publicKey), true);
        if ($sig === false || $key === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return false;
        }

        try {
            return sodium_crypto_sign_verify_detached($sig, strtolower($sha256), $key);
        } catch (SodiumException) {
            return false;
        }
    }

    /** @return array{public: string, secret: string} base64 */
    public static function keypair(): array
    {
        $pair = sodium_crypto_sign_keypair();

        return [
            'public' => base64_encode(sodium_crypto_sign_publickey($pair)),
            'secret' => base64_encode(sodium_crypto_sign_secretkey($pair)),
        ];
    }

    public static function sign(string $sha256, string $secretKey): string
    {
        $key = base64_decode(trim($secretKey), true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new SodiumException('Invalid secret key.');
        }

        return base64_encode(sodium_crypto_sign_detached(strtolower($sha256), $key));
    }
}

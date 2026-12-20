<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Updater;

use MenuMania\FreeCore\Updater\Contract\ManifestSignatureVerifier;

/**
 * Ed25519 verifier backed only by PHP's sodium extension.
 *
 * The public key is supplied by trusted host configuration, never by a
 * package manifest. This class has no key-generation or signing capability.
 */
final class SodiumEd25519SignatureVerifier implements ManifestSignatureVerifier
{
    private string $publicKey;

    public function __construct(string $trustedPublicKey)
    {
        if (!function_exists('sodium_crypto_sign_verify_detached')) {
            throw new UpdaterException('The sodium extension is required for update verification.');
        }

        if (
            !defined('SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES')
            || strlen($trustedPublicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
        ) {
            throw new UpdaterException('The trusted Ed25519 public key is invalid.');
        }

        $this->publicKey = $trustedPublicKey;
    }

    public function verify(string $message, string $signature): bool
    {
        if (
            !function_exists('sodium_crypto_sign_verify_detached')
            || !defined('SODIUM_CRYPTO_SIGN_BYTES')
            || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
        ) {
            return false;
        }

        try {
            return sodium_crypto_sign_verify_detached($signature, $message, $this->publicKey);
        } catch (\Throwable $exception) {
            return false;
        }
    }
}

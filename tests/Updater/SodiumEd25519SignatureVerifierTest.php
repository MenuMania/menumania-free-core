<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Tests\Updater;

use MenuMania\FreeCore\Updater\SodiumEd25519SignatureVerifier;
use MenuMania\FreeCore\Updater\UpdaterException;
use PHPUnit\Framework\TestCase;

final class SodiumEd25519SignatureVerifierTest extends TestCase
{
    public function testVerifiesSignatureUsingTrustedPublicKey(): void
    {
        if (!function_exists('sodium_crypto_sign_keypair')) {
            self::markTestSkipped('The sodium extension is not available.');
        }

        $keyPair = sodium_crypto_sign_keypair();
        $publicKey = sodium_crypto_sign_publickey($keyPair);
        $secretKey = sodium_crypto_sign_secretkey($keyPair);
        $message = '{"package_id":"release-1"}';
        $signature = sodium_crypto_sign_detached($message, $secretKey);

        $verifier = new SodiumEd25519SignatureVerifier($publicKey);

        self::assertTrue($verifier->verify($message, $signature));
        self::assertFalse($verifier->verify($message . 'tampered', $signature));
    }

    public function testRejectsInvalidTrustedPublicKeyLength(): void
    {
        if (!function_exists('sodium_crypto_sign_verify_detached')) {
            self::markTestSkipped('The sodium extension is not available.');
        }

        $this->expectException(UpdaterException::class);
        new SodiumEd25519SignatureVerifier('not-a-public-key');
    }

    public function testRejectsInvalidSignatureLength(): void
    {
        if (!function_exists('sodium_crypto_sign_keypair')) {
            self::markTestSkipped('The sodium extension is not available.');
        }

        $keyPair = sodium_crypto_sign_keypair();
        $publicKey = sodium_crypto_sign_publickey($keyPair);
        $verifier = new SodiumEd25519SignatureVerifier($publicKey);

        self::assertFalse($verifier->verify('message', 'short'));
    }
}

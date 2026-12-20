<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Tests\Updater;

use MenuMania\FreeCore\Updater\SignedPackageManifestVerifier;
use MenuMania\FreeCore\Updater\SodiumEd25519SignatureVerifier;
use MenuMania\FreeCore\Updater\UpdaterException;
use PHPUnit\Framework\TestCase;

final class SignedPackageManifestVerifierTest extends TestCase
{
    public function testReturnsManifestOnlyAfterValidSignatureVerification(): void
    {
        if (!function_exists('sodium_crypto_sign_keypair')) {
            self::markTestSkipped('The sodium extension is not available.');
        }

        $keyPair = sodium_crypto_sign_keypair();
        $publicKey = sodium_crypto_sign_publickey($keyPair);
        $secretKey = sodium_crypto_sign_secretkey($keyPair);
        $manifestJson = json_encode([
            'schema_version' => 1,
            'package_id' => 'signed-release',
            'source_version' => '1.0.0',
            'target_version' => '1.1.0',
            'min_php_version' => '8.0',
            'files' => [
                ['path' => 'app/start.php', 'size' => 4, 'sha256' => str_repeat('a', 64)],
            ],
        ], JSON_THROW_ON_ERROR);

        $manifest = \MenuMania\FreeCore\Updater\PackageManifest::fromJson($manifestJson);
        $signature = sodium_crypto_sign_detached($manifest->canonicalBytes(), $secretKey);
        $verifier = new SignedPackageManifestVerifier(
            new SodiumEd25519SignatureVerifier($publicKey)
        );

        self::assertSame(
            'signed-release',
            $verifier->verify($manifestJson, $signature)->packageId()
        );
    }

    public function testRejectsTamperedManifestSignature(): void
    {
        if (!function_exists('sodium_crypto_sign_keypair')) {
            self::markTestSkipped('The sodium extension is not available.');
        }

        $keyPair = sodium_crypto_sign_keypair();
        $publicKey = sodium_crypto_sign_publickey($keyPair);
        $verifier = new SignedPackageManifestVerifier(
            new SodiumEd25519SignatureVerifier($publicKey)
        );

        $manifestJson = json_encode([
            'schema_version' => 1,
            'package_id' => 'signed-release',
            'source_version' => '1.0.0',
            'target_version' => '1.1.0',
            'min_php_version' => '8.0',
            'files' => [
                ['path' => 'app/start.php', 'size' => 4, 'sha256' => str_repeat('a', 64)],
            ],
        ], JSON_THROW_ON_ERROR);

        $this->expectException(UpdaterException::class);
        $verifier->verify($manifestJson, 'invalid-signature');
    }
}

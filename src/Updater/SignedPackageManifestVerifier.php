<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Updater;

use MenuMania\FreeCore\Updater\Contract\ManifestSignatureVerifier;

/**
 * Parses a manifest and returns it only after detached signature verification.
 */
final class SignedPackageManifestVerifier
{
    private ManifestSignatureVerifier $signatureVerifier;

    public function __construct(ManifestSignatureVerifier $signatureVerifier)
    {
        $this->signatureVerifier = $signatureVerifier;
    }

    public function verify(string $manifestJson, string $signature): PackageManifest
    {
        $manifest = PackageManifest::fromJson($manifestJson);

        if (!$this->signatureVerifier->verify($manifest->canonicalBytes(), $signature)) {
            throw new UpdaterException('The update manifest signature is invalid.');
        }

        return $manifest;
    }
}

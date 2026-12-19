<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Contract;

interface MediaStorage
{
    /**
     * Store media bytes that have already passed application-level validation.
     *
     * The adapter must independently enforce size limits and verify the actual
     * content type; it must not trust a caller-supplied media type alone.
     * Returned references must be opaque and must never expose physical paths.
     */
    public function store(string $contents, string $mediaType): string;

    /**
     * Return stored bytes, or null when the reference does not exist.
     * Access control must be enforced by the consuming application.
     */
    public function retrieve(string $reference): ?string;

    /**
     * Delete a reference. Deleting a missing reference should be harmless.
     */
    public function delete(string $reference): void;
}

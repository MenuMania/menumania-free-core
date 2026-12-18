<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Contract;

interface MediaStorage
{
    /**
     * Store validated media bytes and return an opaque reference.
     * Implementations must not expose physical paths as references.
     */
    public function store(string $contents, string $mediaType): string;

    /** Return the stored bytes, or null when the reference does not exist. */
    public function retrieve(string $reference): ?string;

    public function delete(string $reference): void;
}

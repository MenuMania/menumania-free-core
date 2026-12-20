<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Application;

use MenuMania\FreeCore\Contract\Clock;
use MenuMania\FreeCore\Contract\MediaRetentionRepository;
use MenuMania\FreeCore\Contract\MediaStorage;

/**
 * Host-invoked cleanup workflow. The host supplies scheduling; Core supplies
 * the retention policy and delegates atomic coordination to the repository.
 */
final class MediaRetentionCleanup
{
    public const RETENTION_SECONDS = 604800;

    private MediaRetentionRepository $references;
    private MediaStorage $media;
    private Clock $clock;

    public function __construct(
        MediaRetentionRepository $references,
        MediaStorage $media,
        Clock $clock
    ) {
        $this->references = $references;
        $this->media = $media;
        $this->clock = $clock;
    }

    /** Delete media unreferenced for at least seven days; return the count. */
    public function run(): int
    {
        return $this->references->pruneUnreferencedMedia(
            function (string $reference): void {
                $this->media->delete($reference);
            },
            $this->clock->now(),
            self::RETENTION_SECONDS
        );
    }
}

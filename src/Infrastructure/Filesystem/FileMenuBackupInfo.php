<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Infrastructure\Filesystem;

final class FileMenuBackupInfo
{
    private string $backupId;
    private string $menuId;
    private string $createdAt;
    private string $checksum;

    public function __construct(string $backupId, string $menuId, string $createdAt, string $checksum)
    {
        $this->backupId = $backupId;
        $this->menuId = $menuId;
        $this->createdAt = $createdAt;
        $this->checksum = $checksum;
    }

    public function backupId(): string { return $this->backupId; }
    public function menuId(): string { return $this->menuId; }
    public function createdAt(): string { return $this->createdAt; }
    public function checksum(): string { return $this->checksum; }
}

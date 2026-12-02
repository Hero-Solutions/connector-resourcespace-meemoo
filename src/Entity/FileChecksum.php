<?php

namespace App\Entity;

use App\Repository\FileChecksumRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: FileChecksumRepository::class)]
#[ORM\Table(name: 'file_checksums')]
#[ORM\Index(name: 'idx_resource_image_md5', columns: ['resource_id', 'tiff_image_md5_v1'])]
class FileChecksum
{
    public const PENDING = 'pending';
    public const VERIFY_PENDING = 'pending_verify';
    public const ARCHIVED = 'archived';
    /** This delivery was confirmed. ResourceSpace has a newer original ready for upload. */
    public const NEW_ORIGINAL = 'new_original';
    public const REPLACEMENT = 'replacement';

    #[ORM\Id]
    #[ORM\Column(type: 'string', length: 32)]
    private string $fileChecksum;

    #[ORM\Column(type: 'integer')]
    private int $resourceId;

    #[ORM\Column(name: 'tiff_image_md5_v1', type: 'string', length: 32, nullable: true, options: ['fixed' => true])]
    private ?string $tiffImageMd5 = null;

    #[ORM\Column(name: 'uploaded_at', type: 'bigint', nullable: true)]
    private ?int $uploadedAt = null;

    #[ORM\Column(name: 'source_file_modified', type: 'bigint', nullable: true)]
    private ?int $sourceFileModified = null;

    #[ORM\Column(name: 'file_state', type: 'string', length: 16, nullable: true)]
    private ?string $fileState = null;

    public function getAwaitingSince(): ?int
    {
        return in_array($this->fileState, [self::PENDING, self::VERIFY_PENDING], true) ? $this->uploadedAt : null;
    }

    public function isReplacement(): bool
    {
        return $this->fileState === self::REPLACEMENT;
    }

    public function getFileChecksum(): string
    {
        return $this->fileChecksum;
    }

    public function setFileChecksum(string $fileChecksum): self
    {
        $this->fileChecksum = $fileChecksum;
        return $this;
    }

    public function getResourceId(): int
    {
        return $this->resourceId;
    }

    public function setResourceId(int $resourceId): self
    {
        $this->resourceId = $resourceId;
        return $this;
    }
}

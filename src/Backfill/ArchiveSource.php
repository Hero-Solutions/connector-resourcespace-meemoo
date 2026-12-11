<?php

declare(strict_types=1);

namespace App\Backfill;

interface ArchiveSource
{
    /** Start one export, or poll the supplied job. Return id, status, optional URL and expiry. */
    public function job(string $collection, string $media, ?string $job): array;

    /** Measurements always contain md5, kind, image (nullable) and bytes. */
    public function download(string $url): array;

    public function current(int $id): array;

    public function original(int $id, array $snapshot): array;
}

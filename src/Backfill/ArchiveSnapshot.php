<?php

declare(strict_types=1);

namespace App\Backfill;

use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final class ArchiveSnapshot
{
    private const HEADER = "file_checksum\tresource_id\ttiff_image_md5_v1\tuploaded_at\tfile_state\tsource_file_modified";
    public array $rows = [], $resources = [], $cached = [], $assets = [], $replacements = [];
    public int $outside = 0;
    private ?string $inventory = null;

    public function __construct(
        public readonly string $input,
        private readonly \Closure $isReplacementFilename,
        bool $refresh,
    ) {
        $file = ArchiveJournal::open("$input/file_checksums.tsv", 'rb');
        try {
            if (rtrim((string) fgets($file), "\r\n") !== self::HEADER) {
                throw new RuntimeException('Expected the six-column ResourceSpace backfill TSV.');
            }
            while (($line = fgets($file)) !== false) {
                $row = explode("\t", rtrim($line, "\r\n"));
                if (count($row) !== 6 || !self::md5($row[0]) || isset($this->rows[$row[0]])
                    || !ctype_digit($row[1]) || (int) $row[1] < 1 || ($row[2] !== 'NULL' && !self::md5($row[2]))) {
                    throw new RuntimeException('Invalid or duplicate TSV row.');
                }
                $this->rows[$row[0]] = $row;
                $this->resources[(int) $row[1]] = null;
            }
            if (!feof($file) || !$this->rows) {
                throw new RuntimeException('Incomplete or empty input TSV.');
            }
        } finally {
            fclose($file);
        }

        foreach (ArchiveJournal::lines("$input/resourcespace.jsonl") as $entry) {
            if (isset($entry['format'])) {
                if ($entry['format'] !== 1) {
                    throw new RuntimeException('Unknown ResourceSpace journal format.');
                }
                continue;
            }
            $id = (int) $entry['resource_id'];
            if (!array_key_exists($id, $this->resources)) {
                throw new RuntimeException('ResourceSpace journal and input TSV do not cover the same resources.');
            }
            $this->setCurrent($id, $entry['current'] ?? null);
            $image = $entry['image'] ?? [];
            if (!$refresh && $this->kept($id) && self::md5($image['md5'] ?? '')
                && self::md5($image['tiff_image_md5_v1'] ?? '')) {
                $this->cached[$id] = ['kind' => 'tiff', 'md5' => $image['md5'], 'image' => $image['tiff_image_md5_v1']];
            }
        }
        ksort($this->resources, SORT_NUMERIC);
    }

    public function setCurrent(int $id, ?array $current): void
    {
        if (!array_key_exists($id, $this->resources)) {
            return;
        }
        $this->resources[$id] = $current;
        unset($this->cached[$id], $this->replacements[$id]);
        $row = $this->rows[$current['md5'] ?? ''] ?? null;
        if ($current && (($this->isReplacementFilename)($id, $current['filename'] ?? '')
            || ($row && (int) $row[1] === $id && $row[4] === 'replacement'))) {
            $this->replacements[$id] = true;
        }
    }

    public function kept(int $id): bool
    {
        // Older offloads can still have the original even when the status just says "Offloaded".
        return !empty($this->resources[$id]['filename']) && !isset($this->replacements[$id]);
    }

    public static function md5(string $value): bool
    {
        return preg_match('/^[a-f0-9]{32}$/D', $value) === 1;
    }

    public function loadInventory(string $path): void
    {
        $this->inventory = $path;
        foreach (ArchiveJournal::lines($path) as $record) {
            $this->add($record);
        }
    }

    /** A verified association always needs the historical receipt for this resource. */
    public function issue(array $asset): string
    {
        $row = $this->rows[$asset['md5'] ?? ''] ?? null;
        return match (true) {
            !array_key_exists($asset['id'], $this->resources) => 'outside_snapshot',
            $asset['issue'] !== '' => $asset['issue'],
            $asset['md5'] === null => 'missing_preservation_md5',
            !$row => 'unknown_checksum',
            (int) $row[1] !== $asset['id'] => 'other_resource',
            $row[4] === 'replacement' => 'replacement_conflict',
            default => '',
        };
    }

    public function canMeasure(array $asset, bool $measureUnmatched): bool
    {
        $issue = $this->issue($asset);
        return $issue === '' || ($measureUnmatched && in_array($issue, ['unknown_checksum', 'missing_preservation_md5'], true));
    }

    /** Keep the original key stable when adding descriptive metadata or harvesting again. */
    public static function key(array $asset): string
    {
        $identity = [];
        foreach (['id', 'collection', 'asset', 'media', 'md5', 'issue'] as $field) {
            $identity[$field] = $asset[$field];
        }
        return hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));
    }

    public function versions(): \Generator
    {
        if ($this->inventory === null) {
            yield from $this->assets;
            return;
        }
        $seen = [];
        foreach (ArchiveJournal::lines($this->inventory) as $asset) {
            $key = self::key($asset);
            if (isset($this->assets[$key]) && !isset($seen[$key])) {
                $seen[$key] = true;
                yield $key => $asset;
            }
        }
    }

    public function add(array $asset): void
    {
        if (!array_key_exists($asset['id'], $this->resources)) {
            ++$this->outside;
            return;
        }
        $key = self::key($asset);
        if ($this->inventory !== null) {
            unset($asset['oai']);
        }
        $this->assets[$key] = $asset;
    }

    public function original(int $id, ArchiveJournal $journal): ?array
    {
        return $journal->originals[$id] ?? $this->cached[$id] ?? null;
    }
}

<?php

declare(strict_types=1);

namespace App\Backfill;

use App\Entity\FileChecksum;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Storage for the one-off export. The input and the connector database are never edited. */
#[Exclude]
final class ChecksumTsv
{
    private const HEADER = "file_checksum\tresource_id\ttiff_image_md5_v1\tuploaded_at\tfile_state\tsource_file_modified";
    private array $groups = [];
    private array $changes = [];
    private array $pending = [];
    private int $total;
    private $journal;
    private $source;
    private string $fingerprint;

    public function __construct(string $input, private readonly string $directory)
    {
        $this->source = fopen($input, 'rb');
        $headerLine = $this->source ? (string) fgets($this->source) : '';
        if (rtrim($headerLine, "\r\n") !== self::HEADER) {
            throw new RuntimeException('Expected the six-column file_checksums TSV.');
        }
        $hash = hash_init('sha256');
        hash_update($hash, $headerLine);
        $seen = [];
        while (($line = fgets($this->source)) !== false) {
            hash_update($hash, $line);
            $line = rtrim($line, "\r\n");
            $row = explode("\t", $line);
            if (count($row) !== 6 || !preg_match('/^[a-f0-9]{32}$/D', $row[0])
                || !ctype_digit($row[1]) || (int) $row[1] < 1 || isset($seen[$row[0]])) {
                throw new RuntimeException('Invalid or duplicate checksum row in the input TSV.');
            }
            $seen[$row[0]] = true;
            [$md5, $id, $image, $time, $state] = $row;
            $this->groups[(int) $id][$md5] = $line;
            if ($state !== FileChecksum::REPLACEMENT && ($image === 'NULL' || $time === 'NULL')) {
                $this->pending[(int) $id] = true;
            }
        }
        $this->fingerprint = hash_final($hash);
        if (!feof($this->source)) {
            throw new RuntimeException('Could not read the whole input TSV.');
        }
        unset($seen);
        ksort($this->pending, SORT_NUMERIC);
        $this->total = count($this->pending);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Could not create the result directory.');
        }
        $journalPath = $directory . '/resourcespace.jsonl';
        foreach (['file_checksums.tsv', 'file_checksums.tsv.part', 'resourcespace.jsonl', 'original.tif.part'] as $name) {
            $path = $directory . '/' . $name;
            if (is_link($path) || realpath($path) === realpath($input)) {
                throw new RuntimeException('Choose a result directory separate from the input TSV.');
            }
            if (file_exists($path) && !is_file($journalPath)) {
                throw new RuntimeException('Use a new result directory or resume one with its matching journal.');
            }
        }
        $this->journal = fopen($journalPath, 'c+b');
        if (!$this->journal || !flock($this->journal, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('The result directory is in use or its journal cannot be opened.');
        }
        $header = ['format' => 1, 'input_sha256' => $this->fingerprint];
        $first = true;
        while (($start = ftell($this->journal)) !== false && ($line = fgets($this->journal)) !== false) {
            if (!str_ends_with($line, "\n")) {
                // A stopped process may have written part of the last resource.
                if ($first && !str_starts_with(json_encode($header, JSON_THROW_ON_ERROR) . "\n", $line)) {
                    throw new RuntimeException('Unrecognized result journal. Use a new directory.');
                }
                if (!ftruncate($this->journal, $start) || fseek($this->journal, $start) !== 0) {
                    throw new RuntimeException('Could not recover the last journal entry.');
                }
                break;
            }
            $record = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            if ($first) {
                if ($record !== $header) {
                    throw new RuntimeException('This result directory belongs to another input TSV. Use a new directory.');
                }
                $first = false;
            } else {
                $this->apply($record);
            }
        }
        if ($first) {
            $this->append($header);
        }
        $temporaryTiff = $directory . '/original.tif.part';
        if (is_file($temporaryTiff) && !unlink($temporaryTiff)) {
            throw new RuntimeException('Could not remove the previous interrupted TIFF download.');
        }
    }

    public function totalCount(): int
    {
        return $this->total;
    }

    public function completedCount(): int
    {
        return $this->total - count($this->pending);
    }

    public function remaining(?int $only): \Generator
    {
        if ($only !== null && !isset($this->groups[$only])) {
            throw new RuntimeException("Resource $only does not occur in the input TSV.");
        }
        $ids = $only === null ? array_keys($this->pending) : [$only];
        foreach ($ids as $id) {
            if (!isset($this->pending[$id])) {
                continue;
            }
            $rows = [];
            foreach ($this->groups[$id] as $line) {
                [$md5, , $image, $time, $state] = explode("\t", $line);
                $rows[$md5] = [
                    'image' => $this->changes[$md5]['image'] ?? $image,
                    'time' => $this->changes[$md5]['time'] ?? $time,
                    'state' => $state,
                ];
            }
            yield $id => $rows;
        }
    }

    public function record(array $entry): void
    {
        $this->append($entry);
        $this->apply($entry);
    }

    private function append(array $entry): void
    {
        $line = json_encode($entry, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE) . "\n";
        if (fwrite($this->journal, $line) !== strlen($line) || !fflush($this->journal)) {
            throw new RuntimeException('Could not save progress.');
        }
    }

    private function apply(array $entry): void
    {
        $id = $entry['resource_id'];
        if (!isset($this->groups[$id])) {
            throw new RuntimeException('Unexpected resource in the progress journal.');
        }
        unset($this->pending[$id]);
        if (isset($entry['retry'])) {
            // Retry failures after the other resources, in least-recently-attempted order.
            $this->pending[$id] = true;
        }
        foreach ($entry['changes'] ?? [] as $md5 => $values) {
            if (!isset($this->groups[$id][$md5])
                || (isset($values['image']) && !preg_match('/^[a-f0-9]{32}$/D', $values['image']))
                || (isset($values['time']) && (!is_int($values['time']) || $values['time'] < 1))) {
                throw new RuntimeException("Invalid checksum or timestamp in the journal for resource $id.");
            }
            $this->changes[$md5] = ($this->changes[$md5] ?? []) + $values;
        }
    }

    public function publish(): void
    {
        $result = $this->directory . '/file_checksums.tsv';
        $file = fopen($result . '.part', 'wb');
        if (!$file) {
            throw new RuntimeException('Could not open the output TSV.');
        }
        try {
            rewind($this->source);
            $hash = hash_init('sha256');
            while (($line = fgets($this->source)) !== false) {
                hash_update($hash, $line);
                $row = explode("\t", rtrim($line, "\r\n"));
                $patch = $this->changes[$row[0]] ?? [];
                if ($patch) {
                    if ($row[2] === 'NULL') {
                        $row[2] = $patch['image'] ?? 'NULL';
                    }
                    if ($row[3] === 'NULL') {
                        $row[3] = $patch['time'] ?? 'NULL';
                    }
                    $line = implode("\t", $row) . "\n";
                }
                if (fwrite($file, $line) !== strlen($line)) {
                    throw new RuntimeException('Could not write the output TSV.');
                }
            }
            if (!feof($this->source) || hash_final($hash) !== $this->fingerprint || !fflush($file)) {
                throw new RuntimeException('Could not finish the output TSV.');
            }
        } finally {
            fclose($file);
        }
        if (!rename($result . '.part', $result)) {
            throw new RuntimeException('Could not publish the output TSV.');
        }
    }
}

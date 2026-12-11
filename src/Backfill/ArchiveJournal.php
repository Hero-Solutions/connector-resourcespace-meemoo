<?php

declare(strict_types=1);

namespace App\Backfill;

use App\Util\TiffImageChecksum;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** A dedicated private directory, one writer. Only job IDs are persisted, never signed download URLs. */
#[Exclude]
final class ArchiveJournal
{
    private $file;
    private array $positions = [];
    public readonly int $cutoff;
    public bool $refresh = false;
    public array $linked = [];
    public array $jobs = [], $results = [], $originals = [], $errors = [], $fields = [];

    public function __construct(public readonly string $dir, string $fingerprint)
    {
        if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
            throw new RuntimeException('Cannot create results directory.');
        }
        $path = "$dir/progress.jsonl";
        if (!is_file($path) && array_diff(scandir($dir), ['.', '..'])) {
            throw new RuntimeException('Use an empty directory for the first run.');
        }
        $this->file = self::open($path, 'c+b');
        if (!flock($this->file, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Another archive check is using this directory.');
        }
        $header = ['format' => 1, 'input' => $fingerprint];
        $first = true;
        while (($position = ftell($this->file)) !== false && ($line = fgets($this->file)) !== false) {
            if (!str_ends_with($line, "\n")) {
                if ($first || !ftruncate($this->file, $position) || fseek($this->file, $position) !== 0) {
                    throw new RuntimeException('Cannot recover truncated journal.');
                }
                break;
            }
            $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            if ($first) {
                if ($row !== $header + ['cutoff' => $row['cutoff'] ?? null] || !is_int($row['cutoff'] ?? null)) {
                    throw new RuntimeException('Input or options changed. Use the matching snapshot and results directory.');
                }
                $this->cutoff = $row['cutoff'];
                $first = false;
            } else {
                $this->apply($row, $position);
            }
        }
        if (fseek($this->file, 0, SEEK_END) !== 0) {
            throw new RuntimeException('Cannot append to journal.');
        }
        if ($first) {
            $this->cutoff = time();
            $this->append($header + ['cutoff' => $this->cutoff]);
        }
    }

    public function record(string $type, string|int $key, mixed $value): void
    {
        $event = [$type, $key, $value];
        $position = ftell($this->file);
        if ($position === false) {
            throw new RuntimeException('Cannot determine journal position.');
        }
        $this->append($event);
        $this->apply($event, $position);
    }

    /** Import only measurements from a trusted earlier report that still match this archive version. */
    public function reuse(string $path, ArchiveSnapshot $snapshot): int
    {
        $local = realpath($path);
        if (!$local || !is_file($local)) {
            throw new RuntimeException('Supply a local meemoo.jsonl report for reuse.');
        }
        $count = 0;
        foreach (self::lines($local) as $row) {
            if (($row['format'] ?? null) !== 1 || !isset($row['archive'], $row['verification'])) {
                throw new RuntimeException('Unrecognised meemoo.jsonl format.');
            }
            if ($row['verification'] !== 'verified') {
                continue;
            }
            $key = ArchiveSnapshot::key($row['archive']);
            $asset = $snapshot->assets[$key] ?? null;
            if (!$asset || $snapshot->issue($asset) !== ''
                || isset($this->results[$key]) || isset($this->jobs[$key])) {
                continue;
            }
            $m = $row['measurement'];
            if (!is_array($m) || ArchiveReport::invalidDownload($asset, $m) !== ''
                || !preg_match('/^[a-f0-9]{64}$/D', $m['sha256'] ?? '') || ($m['bytes'] ?? 0) < 1
                || empty($m['pages']) || !array_is_list($m['pages'])) {
                continue;
            }
            $digest = match ([$m['kind'], $m['algorithm'] ?? null]) {
                ['tiff', 'tiff_image_md5_v1'] => TiffImageChecksum::digest($m['pages']),
                ['jpeg', 'jpeg_image_sha256_v1'] => hash('sha256', json_encode(array_values($m['pages'][0]), JSON_THROW_ON_ERROR)),
                default => null,
            };
            if ($digest !== $m['image']) {
                throw new RuntimeException('Saved image components disagree with the checksum. Check the source report.');
            }
            $m['reused_at'] = gmdate('Y-m-d\TH:i:s\Z');
            $this->record('result', $key, $m);
            ++$count;
        }
        return $count;
    }

    private function append(array $event): void
    {
        self::put($this->file, json_encode($event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
        if (!fflush($this->file)) {
            throw new RuntimeException('Cannot save progress.');
        }
    }

    /** Read the detailed evidence one entry at a time. */
    public function detail(string $type, string|int $key): ?array
    {
        if (!isset($this->positions[$type][$key])) {
            return null;
        }
        try {
            if (fseek($this->file, $this->positions[$type][$key]) !== 0) {
                throw new RuntimeException('Cannot seek to journal entry.');
            }
            [$savedType, $savedKey, $value] = json_decode((string) fgets($this->file), true, flags: JSON_THROW_ON_ERROR);
            if ($savedType !== $type || $savedKey !== $key) {
                throw new RuntimeException('Entry does not match its journal key.');
            }
            return $value;
        } finally {
            if (fseek($this->file, 0, SEEK_END) !== 0) {
                throw new RuntimeException('Cannot restore journal position.');
            }
        }
    }

    private function apply(array $event, int $position): void
    {
        [$type, $key, $value] = $event;
        if ($type === 'result' || $type === 'rs') {
            $this->positions[$type][$key] = $position;
            $value = array_intersect_key($value, ['md5' => true, 'kind' => true, 'image' => true, 'bytes' => true]);
        }
        switch ($type) {
            case 'links':
                $this->positions[$type][$key] = $position;
                $this->linked[$key] = $value['error'];
                break;
            case 'refresh':
                $this->refresh = true;
                break;
            case 'job':
                if ($value === null) {
                    unset($this->jobs[$key]);
                } else {
                    $this->jobs[$key] = $value;
                }
                break;
            case 'result':
                $this->results[$key] = $value;
                unset($this->jobs[$key], $this->errors[$key]);
                break;
            case 'rs':
                $this->originals[$key] = $value;
                unset($this->errors["rs-$key"]);
                break;
            case 'fields':
                $this->fields[$key] = $value;
                unset($this->errors["rs-$key"]);
                break;
            case 'error':
                $this->errors[$key] = $value;
                break;
            default:
                throw new RuntimeException('Unknown progress event.');
        }
    }

    public static function open(string $path, string $mode)
    {
        if (is_link($path) || !($file = fopen($path, $mode))) {
            throw new RuntimeException('Cannot open local archive check file.');
        }
        return $file;
    }

    public static function put($file, string $text): void
    {
        if (fwrite($file, $text) !== strlen($text)) {
            throw new RuntimeException('Could not write the complete result. Check free disk space.');
        }
    }

    public static function publish(string $path): void
    {
        if (!rename("$path.part", $path)) {
            throw new RuntimeException('Cannot publish results.');
        }
    }

    public static function write(string $path, string $contents): void
    {
        $file = self::open("$path.part", 'wb');
        try {
            self::put($file, $contents);
            if (!fflush($file)) {
                throw new RuntimeException('Could not flush output.');
            }
        } finally {
            fclose($file);
        }
        self::publish($path);
    }

    public static function lines(string $path): \Generator
    {
        $file = self::open($path, 'rb');
        try {
            while (($line = fgets($file)) !== false) {
                if (!str_ends_with($line, "\n")) {
                    throw new RuntimeException('Incomplete JSONL row.');
                }
                yield json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            }
            if (!feof($file)) {
                throw new RuntimeException('Incomplete JSONL read.');
            }
        } finally {
            fclose($file);
        }
    }
}

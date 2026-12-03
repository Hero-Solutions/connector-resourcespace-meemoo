<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Backfill\OffloadHistory;
use App\Command\BackfillOffloadMetadataCommand;
use App\ResourceSpace\ResourceSpace;
use App\Util\TiffImageChecksum;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

// No kernel, live configuration or network. Every original is a generated local fixture.
final class BackfillResourceSpace extends ResourceSpace
{
    public array $metadata = [], $logs = [], $files = [], $reads = [], $downloads = [], $failLog = [];

    public function __construct() {}

    public function getRawResourceFieldData($id, ?bool &$requestFailed = null): mixed
    {
        $requestFailed = false;
        $this->reads[] = $id;
        return $this->metadata[$id] ?? null;
    }

    public function getResourceLog($id, ?bool &$requestFailed = null): ?array
    {
        $requestFailed = $this->failLog[$id] ?? false;
        return $requestFailed ? null : ($this->logs[$id] ?? []);
    }

    public function isReplacementFilename($id, $filename): bool
    {
        return str_starts_with((string) $filename, $id . 'hpr_');
    }

    public function getResourceUrl($id, $extension): mixed
    {
        $this->downloads[] = $id;
        return $this->files[$id] ?? null;
    }
}

function fields(string $status, string $filename, string $md5, string $time): array
{
    $values = ['status' => $status, 'originalfilename' => $filename, 'md5checksum' => $md5,
        'file_time' => $time, 'metadata_time' => '2025-11-03T04:05:06Z'];
    $out = [];
    foreach ($values as $name => $value) {
        $out[] = ['ref' => count($out) + 1, 'name' => $name, 'title' => 'RS ' . $name, 'value' => $value];
    }
    return $out;
}

function edit(int $ref, string $date, int $field, ?string $before, string $user = 'fixture'): array
{
    return ['ref' => $ref, 'resource_type_field' => $field, 'type' => 'e', 'title' => '', 'date' => $date,
        'previous_value' => $before, 'username' => $user];
}

function readTable(string $file): array
{
    $result = [];
    foreach (array_slice(file($file, FILE_IGNORE_NEW_LINES), 1) as $line) {
        $row = explode("\t", $line);
        $result[$row[0]] = $row;
    }
    return $result;
}

$dir = sys_get_temp_dir() . '/backfill-test-' . bin2hex(random_bytes(6));
mkdir($dir);
$out = $dir . '/results';
$input = $dir . '/input.tsv';
try {
    $base = new Imagick();
    $base->newImage(3, 2, new ImagickPixel('rgb(23,51,98)'), 'TIFF');
    $base->writeImage('TIFF:' . $dir . '/kept.tif');
    $base->setImageProperty('comment', 'Changed credit');
    $base->writeImage('TIFF:' . $dir . '/edited.tif');
    $base->clear();
    $kept = md5_file($dir . '/kept.tif');
    $edited = md5_file($dir . '/edited.tif');
    $image = TiffImageChecksum::calculate($dir . '/kept.tif');
    check($kept !== $edited && TiffImageChecksum::calculate($dir . '/edited.tif') === $image, 'Fixture must change only metadata.');

    $rs = new BackfillResourceSpace();
    $params = new ParameterBag(['offload_status_field' => ['key' => 'status', 'values' => [
        'offloaded_but_keep_original' => 'Kept', 'offload_pending' => 'Pending', 'offload_pending_but_keep_original' => 'Pending kept']],
        'resourcespace_metadata_fields' => ['offload_timestamp_resource' => 'file_time'], 'resourcespace_api' => ['username' => 'fixture']]);
    $time = '2024-05-01T10:00:00Z';
    $next = '2024-06-02T09:00:00+02:00';
    $a = md5('original A'); $b = md5('original B'); $jpg = md5('replacement');
    $missing = md5('unavailable older file'); $other = md5('JPEG'); $untouched = md5('done');
    $retry = md5('retried original');
    $rs->metadata = [
        1 => fields('Kept', 'kept.TIF', $kept, $time),
        2 => fields('Offloaded', '2hpr_photo.jpg', $jpg, $next),
        3 => fields('Kept', 'edited.tif', $missing, '2024-05-01'),
        4 => fields('Kept', 'retained.jpg', $other, '2024-05-01'),
        5 => fields('Kept', '5hpr_image.jpg', $jpg, $time),
        6 => fields('Pending', 'pending.tif', $retry, $time),
    ];
    $rs->files = [1 => $dir . '/kept.tif', 3 => $dir . '/edited.tif'];
    $rs->logs[2] = [
        edit(9, '2024-06-04 10:00:00', 3, $b), // B became the local JPEG.
        edit(2, '2024-05-01 12:00:01', 4, ''), // A written just before the file time.
        edit(5, '2024-06-02 09:00:00', 4, $time), // B written just after the file time.
        edit(1, '2024-05-01 12:00:00', 3, ''),
        edit(6, '2024-06-02 09:00:02', 3, $a),
        edit(3, '2024-05-01 12:00:02', 1, 'Ready'), edit(4, '2024-05-04 10:00:00', 1, 'Pending'),
        edit(7, '2024-06-02 09:00:02', 1, 'Offloaded'), edit(10, '2024-06-04 10:00:01', 1, 'Pending'),
        edit(8, '2024-06-03 14:25:00', 5, ''), // The metadata-only timestamp must be ignored.
    ];
    $rs->logs[3] = [edit(12, '2024-05-01 12:00:01', 4, '2023-07-01T16:00:00Z', 'other')];
    $rs->failLog[6] = true;
    $header = "file_checksum\tresource_id\ttiff_image_md5_v1\tuploaded_at\tfile_state\tsource_file_modified\n";
    $sourceRows = [
        [$jpg, 2, 'NULL', 'NULL', 'NULL', 'NULL'], [$kept, 1, 'NULL', 'NULL', 'archived', '1540000123'],
        [$b, 2, 'NULL', 'NULL', 'NULL', 'NULL'], [$missing, 3, 'NULL', 'NULL', 'archived', 'NULL'],
        [$a, 2, 'NULL', 'NULL', 'NULL', 'NULL'], [$other, 4, 'NULL', 'NULL', 'archived', 'NULL'],
        [md5('stale preview status'), 5, 'NULL', 'NULL', 'NULL', 'NULL'], [$retry, 6, 'NULL', 'NULL', 'pending', 'NULL'],
        [$untouched, 7, $image, '1600000000', 'archived', 'NULL'],
        [md5('preview only'), 8, 'NULL', 'NULL', 'replacement', 'NULL'],
    ];
    $contents = $header;
    foreach ($sourceRows as $row) {
        $contents .= implode("\t", $row) . "\n";
    }
    file_put_contents($input, $contents);
    $test = new CommandTester(new BackfillOffloadMetadataCommand($rs, $params));
    $run = static function (array $opts = [], bool $verbose = false) use ($input, $out, $test): int {
        $verbosity = $verbose ? OutputInterface::VERBOSITY_VERBOSE : OutputInterface::VERBOSITY_NORMAL;
        return $test->execute($opts + ['input' => $input, 'directory' => $out], ['verbosity' => $verbosity]);
    };
    check($run(['--limit' => '1']) === 0 && $rs->reads === [1, 1], 'A limited run must stop after the requested batch.');
    $summary = $test->getDisplay();
    check(str_contains($summary, '1/6 resources complete overall') && preg_match('/Image checksums added to TSV +1/', $summary)
        && !str_contains($summary, 'kept.TIF'), 'Normal output summarizes progress across batches without per-file details.');
    check(count(readTable($out . '/file_checksums.tsv')) === count($sourceRows), 'Even a limited output must retain all receipts.');
    file_put_contents($out . '/resourcespace.jsonl', '{"resource_id":2', FILE_APPEND);
    file_put_contents($out . '/original.tif.part', 'interrupted download');
    check($run(verbose: true) === 1, 'A temporary history error should produce a failed exit code.');
    $details = $test->getDisplay();
    check(str_contains($details, '[2/6] Resource 2') && str_contains($details, '5/6 resources complete overall'),
        'Resume counts distinct eligible resources and leaves failures outstanding.');
    check(str_contains($details, "Offload time 2024-06-02T07:00:00Z (added to TSV for file MD5 $b)")
        && str_contains($details, 'Possible offload time 2023-07-01T16:00:00Z (JSONL only)')
        && str_contains($details, 'Possible offload time 2024-05-01 (JSONL only)')
        && !str_contains($details, '2025-11-03'), 'Show actual and possible file offload times without using metadata sync times.');
    check(str_contains($details, 'File edited.tif') && str_contains($details, 'Downloading original TIFF')
        && str_contains($details, "Image checksum $image (JSONL only, file MD5 $edited")
        && preg_match('/Image checksums saved in JSONL +1/', $details) && preg_match('/Image checksums added to TSV +0/', $details),
        'Report calculated checksums even when the TSV cannot use them.');
    check($rs->reads === [1, 1, 2, 2, 3, 4, 5, 6], 'Only recheck metadata for positive upload-time matches.');
    $rs->failLog[6] = false;
    check($run(verbose: true) === 0 && end($rs->reads) === 6 && count($rs->reads) === 9, 'Resume must retry the outstanding resource.');
    check(str_contains($test->getDisplay(), '[6/6] Resource 6') && str_contains($test->getDisplay(), '6/6 resources complete overall'),
        'The retried resource counts once when complete.');
    check($run() === 0 && count($rs->reads) === 9, 'A completed run must not repeat any ResourceSpace requests.');
    $result = readTable($out . '/file_checksums.tsv');
    check(array_keys($result) === array_column($sourceRows, 0) && file_get_contents($input) === $contents, 'Preserve input rows, keys and order.');
    check($result[$a][3] === (string) strtotime($time) && $result[$b][3] === (string) strtotime($next), 'Each version needs its own exact UTC time.');
    check($result[$kept] === [$kept, '1', $image, (string) strtotime($time), 'archived', '1540000123'], 'Fill the matched kept TIFF only.');
    check($result[$jpg][3] === 'NULL' && $result[$missing][2] === 'NULL' && $result[$other][3] === 'NULL', 'Exclude previews, unmatched pixels and date-only values.');
    check($rs->downloads === [1, 3] && !file_exists($out . '/original.tif.part'), 'Only retained TIFFs may be downloaded, and none left behind.');
    $evidence = array_map(static fn ($line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($out . '/resourcespace.jsonl'));
    $byId = array_column(array_slice($evidence, 1), null, 'resource_id');
    check($byId[3]['image'] === ['md5' => $edited, 'tiff_image_md5_v1' => $image], 'Keep both measured hashes even when no historical receipt matches.');
    check(count($byId[2]['history']) === 9 && $byId[2]['current']['md5'] === $jpg, 'Keep relevant audit evidence for review.');
    check($result[$untouched][3] === '1600000000' && $result[$untouched][2] === $image, 'Existing populated fields must survive.');
    $fieldMap = ['time' => 'file_time', 'md5' => 'md5checksum', 'status' => 'status', 'filename' => 'originalfilename'];
    $single = [$a => ['state' => 'NULL'], $jpg => ['state' => 'NULL']];
    $metadata = fields('Offloaded', '2hpr_x.jpg', $jpg, $time);
    $history = [edit(1, '2024-05-01 12:00:00', 4, ''), edit(3, '2024-05-05 15:00:00', 3, $a)];
    $times = static fn ($entries) => OffloadHistory::uploadTimes(OffloadHistory::edits($entries, $metadata, $fieldMap, 'fixture'), $single, $jpg, ['Pending']);
    check($times($history) === [$a => strtotime($time)], 'An unchanged original MD5 may be proven by the later preview edit.');
    $diffOnly = $history;
    unset($diffOnly[1]['previous_value']);
    $diffOnly[1]['diff'] = "[-] $a [+] $jpg";
    check($times($diffOnly) === [$a => strtotime($time)], 'Recover the old value from an explicit ResourceSpace removal in a diff.');
    $history[0]['username'] = 'another user';
    check($times($history) === [], 'Manual time edits cannot assign upload receipts.');
    $history[0]['username'] = 'fixture';
    $history[] = edit(2, '2024-05-01 12:00:01', 4, $next);
    check($times($history) === [], 'Do not choose between competing upload times.');
    $nearby = [edit(1, '2024-05-01 12:00:00', 4, ''), edit(2, '2024-05-01 12:00:01', 3, '')];
    $events = OffloadHistory::edits($nearby, fields('Offloaded', 'photo.tif', $a, $time), $fieldMap, 'fixture');
    check(OffloadHistory::uploadTimes($events, [$a => ['state' => 'NULL'], $b => ['state' => 'NULL']], null, ['Pending']) === [],
        'Closeness in time alone does not identify a historical version.');
    check(OffloadHistory::uploadTime('2025-02-31T12:00:00Z') === null && OffloadHistory::uploadTime('2025-12-01 14:35:10') === null, 'Do not guess calendar dates or time zones.');
    file_put_contents($input, $contents . md5('extra') . "\t8\tNULL\tNULL\tNULL\tNULL\n");
    check($run() === 1, 'Reject a different input for an existing journal.');
    echo "Historical offload backfill tests passed.\n";
} finally {
    foreach ([$out . '/file_checksums.tsv', $out . '/file_checksums.tsv.part', $out . '/original.tif.part', $out . '/resourcespace.jsonl',
        $input, $dir . '/kept.tif', $dir . '/edited.tif'] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    if (is_dir($out)) {
        rmdir($out);
    }
    rmdir($dir);
}

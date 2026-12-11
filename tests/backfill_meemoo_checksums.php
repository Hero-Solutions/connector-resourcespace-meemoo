<?php

declare(strict_types=1);

// Standalone fixtures. No Symfony kernel, configuration files, database or network requests.
require dirname(__DIR__) . '/vendor/autoload.php';

use App\Backfill\ArchiveFailure;
use App\Backfill\ArchiveInventory;
use App\Backfill\ArchiveJournal;
use App\Backfill\ArchiveQueue;
use App\Backfill\ArchiveReport;
use App\Backfill\ArchiveSnapshot;
use App\Backfill\ArchiveSource;
use App\Backfill\MeemooArchiveSource;
use App\Command\BackfillMeemooChecksumsCommand;
use App\ResourceSpace\ResourceSpace;
use Phpoaipmh\ClientInterface;
use Phpoaipmh\Exception\HttpException;
use Phpoaipmh\Exception\OaipmhException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function table(string $path): array
{
    $lines = array_map(static fn ($line) => explode("\t", $line), file($path, FILE_IGNORE_NEW_LINES));
    $header = array_shift($lines);
    return array_map(static fn ($row) => array_combine($header, $row), $lines);
}

final class FixtureOai implements ClientInterface
{
    public int $calls = 0;
    public array $lookups = [], $failures = [];

    public function getHttpAdapter() { throw new LogicException('No HTTP adapter'); }

    public function request($verb, array $params = []): SimpleXMLElement
    {
        ++$this->calls;
        if ($verb === 'GetRecord') {
            check($params['metadataPrefix'] === 'fixture', 'Wrong targeted metadata format');
            $asset = $params['identifier'];
            $this->lookups[] = $asset;
            if (($this->failures[$asset] ?? 0) > 0) {
                --$this->failures[$asset];
                throw new HttpException('', 'fixture outage', 503);
            }
            $media = substr($asset, 6);
            $id = match ($media) { 'a', 'b', 'unknown' => 1, 'c' => 2, 'g' => 7, default => 99 };
            return new SimpleXMLElement('<OAI-PMH xmlns="urn:oai" xmlns:mets="urn:mets"><GetRecord>'
                . $this->record($id, $media) . '</GetRecord></OAI-PMH>');
        }
        if ($verb === 'Identify') {
            return new SimpleXMLElement('<OAI-PMH><Identify><earliestDatestamp>2025-01-01T00:00:00Z</earliestDatestamp>'
                . '<granularity>YYYY-MM-DDThh:mm:ssZ</granularity></Identify></OAI-PMH>');
        }
        if (isset($params['resumptionToken'])) {
            check(count($params) === 1, 'Resumption token must be used alone');
            if ($params['resumptionToken'] === 'broken') {
                throw new OaipmhException('badResumptionToken', 'fixture');
            }
            return $this->page($this->record(1, 'b') . $this->record(2, 'c')
                . $this->record(3, 'd') . $this->record(4, 'e') . $this->record(5, 'f')
                . $this->record(6, 'g') . $this->record(7, 'h') . $this->record(8, 'i', 'Waiting')
                . $this->record(99, 'outside') . '<record><header status="deleted"/></record>', '', 11);
        }
        check($params['metadataPrefix'] === 'fixture', 'Missing metadata prefix');
        if ($params['from'] === '2025-01-01T00:00:02Z') {
            throw new OaipmhException('noRecordsMatch', 'empty');
        }
        check($params['from'] === '2025-01-01T00:00:00Z', 'Gap between split windows');
        if ($params['until'] === '2025-01-01T00:00:03Z') {
            return $this->page($this->record(1, 'partial'), 'broken', 11);
        }
        check($params['until'] === '2025-01-01T00:00:01Z', 'Wrong split point');
        return $this->page($this->record(1, 'a'), 'next', 11);
    }

    private function record(int $id, string $media, string $status = 'Done'): string
    {
        $md5 = strtoupper(md5($media));
        return "<record><header><identifier>asset-$media</identifier><datestamp>2025-01-01</datestamp></header><metadata><mets:mets>"
            . '<mets:originalName>scan.tif</mets:originalName><mets:created>2024-01-01</mets:created>'
            . '<mets:created>2024-01-03</mets:created><mets:accessToken>fixture-secret-private</mets:accessToken>'
            . '<mets:link>https://fixture.invalid/download?key=fixture-secret-link</mets:link>'
            . "<mets:rs><mets:id>$id</mets:id></mets:rs><mets:media>$media</mets:media><mets:status>$status</mets:status>"
            . "<mets:fileSec><mets:fileGrp><mets:file USE=\"PRESERVATION\" CHECKSUMTYPE=\"MD5\" CHECKSUM=\"$md5\"/>"
            . '</mets:fileGrp></mets:fileSec></mets:mets></metadata></record>';
    }

    private function page(string $records, string $token, int $size): SimpleXMLElement
    {
        return new SimpleXMLElement('<OAI-PMH xmlns="urn:oai" xmlns:mets="urn:mets"><ListRecords>'
            . $records . "<resumptionToken completeListSize=\"$size\">$token</resumptionToken></ListRecords></OAI-PMH>");
    }
}

final class FixtureExports implements ArchiveSource
{
    public array $requests = [], $reads = [];
    public bool $interrupt = true, $expired = true, $failOriginal = true, $fixed = false;

    public function job(string $collection, string $media, ?string $job): array
    {
        check($collection === 'fixture', 'Wrong collection');
        if ($job === null) {
            $this->requests[] = $media;
            return ['id' => "job-$media", 'status' => 'Waiting'];
        }
        check($job === "job-$media", 'Wrong job on resume');
        if ($this->interrupt) {
            $this->interrupt = false;
            throw new LogicException('simulated interruption');
        }
        if ($media === 'b' && $this->expired) {
            $this->expired = false;
            return ['id' => $job, 'status' => 'Expired'];
        }
        return ['id' => $job, 'status' => 'Completed', 'url' => "fixture-secret-$media"];
    }

    public function download(string $url): array
    {
        $name = substr($url, strlen('fixture-secret-'));
        if (in_array($name, ['c', 'e', 'unknown'], true)) {
            return self::measured($name);
        }
        return [
            'kind' => $name === 'e' ? 'jpeg' : 'tiff',
            'md5' => md5($name === 'd' && !$this->fixed ? 'wrong' : $name),
            'image' => match ($name) {
                'a', 'missing' => md5('pixels'), default => md5("pixels-$name"),
            },
            'bytes' => 42,
        ];
    }

    public static function measured(string $name): array
    {
        $jpeg = $name === 'e';
        $page = ['width' => 1, 'height' => 1, 'depth' => 8, 'colorspace' => $jpeg ? 13 : 'srgb',
            'orientation' => $jpeg ? 1 : 'topleft', 'icc' => null, 'pixels' => hash('sha256', $name)];
        return ['kind' => $jpeg ? 'jpeg' : 'tiff', 'md5' => md5($name), 'sha256' => hash('sha256', $name),
            'algorithm' => $jpeg ? 'jpeg_image_sha256_v1' : 'tiff_image_md5_v1', 'pages' => [$page],
            'image' => $jpeg ? hash('sha256', json_encode(array_values($page))) : md5(json_encode([$page])),
            'embedded' => [['xmp' => ['rights' => 'fixture credit']]], 'bytes' => 42];
    }

    public function current(int $id): array
    {
        throw new LogicException('Unexpected resource field read');
    }

    public function original(int $id, array $snapshot): array
    {
        $this->reads[] = $id;
        if ($id === 4 && $this->failOriginal) {
            throw new ArchiveFailure('rs_unexpected_file_type');
        }
        return ['md5' => md5('edited'), 'kind' => $id === 4 ? 'jpeg' : 'tiff',
            'image' => $id === 4 ? self::measured('e')['image'] : md5('new-scan'), 'bytes' => 44];
    }
}

$root = sys_get_temp_dir() . '/archive-fixture-' . bin2hex(random_bytes(10));
mkdir($root, 0700);
$out = "$root/out";
$log = static function (string $message): void {};
try {
    $tsv = "file_checksum\tresource_id\ttiff_image_md5_v1\tuploaded_at\tfile_state\tsource_file_modified\n";
    $json = "{\"format\":1}\n";
    foreach ([1 => 'ab', 2 => 'c', 3 => 'd', 4 => 'e', 5 => 'f', 6 => 'h', 7 => 'g', 8 => 'i', 9 => 'z'] as $id => $names) {
        foreach (str_split($names) as $name) {
            $existing = $name === 'f' ? md5('old') : 'NULL';
            $state = $name === 'g' ? 'replacement' : 'archived';
            $tsv .= md5($name) . "\t$id\t$existing\t123\t$state\t456\n";
        }
        $entry = ['resource_id' => $id, 'current' => ['filename' => in_array($id, [1, 4], true) ? "photo-$id" : "{$id}hpr_preview.jpg",
            'md5' => md5(in_array($id, [1, 4], true) ? $names[0] : 'preview-' . $id), 'status' => $id === 1 ? 'Kept' : 'Offloaded']];
        if ($id === 1) {
            $entry['image'] = ['md5' => md5('metadata-only'), 'tiff_image_md5_v1' => md5('pixels')];
        }
        $json .= json_encode($entry) . "\n";
    }
    file_put_contents("$root/file_checksums.tsv", $tsv);
    file_put_contents("$root/resourcespace.jsonl", $json);
    $replacement = static fn ($id, $name) => str_starts_with($name, $id . 'hpr_');
    $s = new ArchiveSnapshot($root, $replacement, false);
    $j = new ArchiveJournal($out, 'fixture');
    $config = ['metadata_prefix' => 'fixture', 'namespace' => 'mets', 'resource_data_xpath' => 'mets:rs',
        'resourcespace_id' => 'mets:id', 'media_id_xpath' => 'mets:media', 'archive_status_xpath' => 'mets:status',
        'completed_status' => ['Done']];
    $oai = new FixtureOai();
    $inventory = new ArchiveInventory($config, $out, strtotime('2025-01-01T00:00:03Z'), $log, $s, [0, 0]);
    foreach ($inventory->collect('fixture', $oai) as $asset) {
        file_put_contents("$out/inventory.jsonl", json_encode($asset) . "\n", FILE_APPEND);
    }
    $s->loadInventory("$out/inventory.jsonl");
    $calls = $oai->calls;
    foreach ($inventory->collect('fixture', $oai) as $asset) {
        $s->add($asset);
    }
    check($calls === $oai->calls && count($s->assets) === 9 && !isset($s->resources[99]), 'Inventory resume, scope, splitting or paging failed');
    $api = new FixtureExports();
    try {
        (new ArchiveQueue($s, $j, $api, $log, 0))->run(2, 2, 1, false);
        throw new RuntimeException('Interruption missing');
    } catch (LogicException $e) {
        check($e->getMessage() === 'simulated interruption', 'Unexpected interruption');
    }
    check(count($j->jobs) === 2, 'Must journal both pending jobs before polling');
    unset($j);
    file_put_contents("$out/progress.jsonl", '{"partial"', FILE_APPEND);
    $j = new ArchiveJournal($out, 'fixture');
    (new ArchiveQueue($s, $j, $api, $log, 0))->run(2, 2, 1, false);
    check($api->requests === ['a', 'b', 'b'] && !$api->reads, 'Reused jobs, expiry renewal, limit or cached comparison failed');
    (new ArchiveQueue($s, $j, $api, $log, 0))->run(3, 100, null, false);
    $report = ArchiveReport::save($s, $j);
    check($report['added_tiff_checksums'] === 3 && $report['mixed_versions'] === 1 && $report['no_archive_record'] === 1, 'Incorrect report totals');
    $versions = array_column(table("$out/comparison.tsv"), null, 'media');
    check(!isset($versions['outside']) && !array_intersect(['outside', 'g', 'h', 'i'], $api->requests), 'Unrelated, mismatched or unconfirmed record exported');
    check($versions['a']['comparison'] === 'same_image' && $versions['b']['comparison'] === 'different_image', 'Multiple versions collapsed or incorrectly compared');
    check($versions['d']['verification'] === 'archive_md5_mismatch', 'Bad download accepted');
    $manual = array_column(table("$out/review_candidates.tsv"), null, 'media');
    check($manual['d']['preservation_md5'] === md5('d') && $manual['d']['download_md5'] === md5('wrong')
        && $manual['d']['archive_image'] === md5('pixels-d') && $manual['d']['candidate_file_md5s'] === md5('d')
        && $manual['d']['decision'] === '', 'Missing evidence for a mismatch found after download');
    check($versions['e']['comparison'] === 'rs_unexpected_file_type', 'ResourceSpace failure not reported');
    check($versions['f']['receipt'] === 'existing_checksum_conflict', 'Existing hash conflict hidden');
    check($versions['g']['receipt'] === 'other_resource' && $versions['h']['receipt'] === 'other_resource', 'Cross-resource association');
    check($versions['i']['verification'] === 'archive_not_confirmed' && !in_array('i', $api->requests, true), 'Incomplete archive exported');
    $api->fixed = true;
    $api->failOriginal = false;
    (new ArchiveQueue($s, $j, $api, $log, 0))->run(2, 100, null, true);
    $report = ArchiveReport::save($s, $j);
    $versions = array_column(table("$out/comparison.tsv"), null, 'media');
    $evidence = [];
    foreach (ArchiveJournal::lines("$out/meemoo.jsonl") as $item) {
        $evidence[$item['archive']['media']] = $item;
    }
    $c = $evidence['c'];
    check($c['measurement']['pages'] === FixtureExports::measured('c')['pages']
        && $c['measurement']['embedded'][0]['xmp']['rights'] === 'fixture credit'
        && $c['measurement']['export']['job_id'] === 'job-c', 'Lost measurement details');
    check(in_array('scan.tif', $c['archive']['oai']['fields'], true)
        && in_array('2024-01-01', $c['archive']['oai']['fields'], true)
        && in_array('2024-01-03', $c['archive']['oai']['fields'], true)
        && !str_contains(file_get_contents("$out/meemoo.jsonl"), 'fixture-secret'), 'Metadata loss or sensitive data in report');
    $later = new ArchiveSnapshot($root, $replacement, false);
    $updated = $c['archive'];
    $updated['oai']['datestamp'] = '2026-01-01';
    $later->add($updated);
    $later->add($evidence['e']['archive']);
    $changed = $updated;
    $changed['md5'] = md5('new version');
    $later->add($changed);
    $reuse = new ArchiveJournal("$root/later", 'another-input');
    check($reuse->reuse("$out/meemoo.jsonl", $later) === 2
        && isset($reuse->results[ArchiveSnapshot::key($updated)])
        && !isset($reuse->results[ArchiveSnapshot::key($changed)]), 'Reused wrong archive version');
    unset($reuse);
    $reuse = new ArchiveJournal("$root/later", 'another-input');
    check($reuse->detail('result', ArchiveSnapshot::key($updated))['pages'] === $c['measurement']['pages']
        && $reuse->reuse("$out/meemoo.jsonl", $later) === 0, 'Resume lost measurement or duplicated import');
    $bad = $c;
    $bad['measurement']['pages'][0]['width'] = 999;
    file_put_contents("$root/bad.jsonl", json_encode($bad) . "\n");
    $invalid = new ArchiveJournal("$root/invalid", 'invalid');
    try {
        $invalid->reuse("$root/bad.jsonl", $later);
        throw new LogicException('Accepted inconsistent image details');
    } catch (RuntimeException $e) {
        check(str_contains($e->getMessage(), 'disagree'), 'Unexpected measurement validation error');
    }
    unset($invalid, $reuse);
    check($versions['e']['comparison'] === 'same_image' && $report['added_tiff_checksums'] === 4, 'Retry or JPEG comparison failed');
    check($api->reads === [4, 4] && count($api->requests) === 8, 'Unnecessary extra downloads');
    $rows = array_column(table("$out/file_checksums.tsv"), null, 'file_checksum');
    check($rows[md5('e')]['tiff_image_md5_v1'] === 'NULL' && $rows[md5('f')]['tiff_image_md5_v1'] === md5('old'), 'Unsafe TSV overwrite');
    check($rows[md5('b')]['tiff_image_md5_v1'] === md5('pixels-b') && $rows[md5('b')]['uploaded_at'] === '123', 'Archive measurement lost on differing RS scan');
    check(file_get_contents("$root/file_checksums.tsv") === $tsv, 'Input modified');
    $fresh = new ArchiveSnapshot($root, $replacement, true);
    $fresh->loadInventory("$out/inventory.jsonl");
    (new ArchiveQueue($fresh, $j, $api, $log, 0))->run(2, 100, 1, false);
    check($api->reads === [4, 4, 1] && count($api->requests) === 8, 'Refreshing RS should not repeat archive exports');
    check(ArchiveReport::save($fresh, $j)['different'] === 1, 'Fresh measurement must override snapshot');
    // Some old preview filenames still have the archived TIFF's MD5 in the RS field.
    $fresh->setCurrent(2, ['filename' => '2hpr_preview.jpg', 'status' => 'Offloaded', 'md5' => md5('c')]);
    $summary = ArchiveReport::save($fresh, $j, 2);
    check($summary['target_needs_review'] === 0, 'A preview filename must not invalidate an exact archive receipt');
    $rows = array_column(table("$out/file_checksums.tsv"), null, 'file_checksum');
    check($rows[md5('c')]['tiff_image_md5_v1'] === FixtureExports::measured('c')['image'], 'Verified archive checksum missing');
    $unverified = array_column(table("$out/unverified_receipts.tsv"), null, 'file_checksum');
    check($unverified[md5('g')]['reason'] === 'local_replacement' && $unverified[md5('z')]['reason'] === 'no_verified_version',
        'Missing archives and local replacements must remain distinguishable');
    $j->record('refresh', 0, true);
    unset($j);
    $j = new ArchiveJournal($out, 'fixture');
    check($j->refresh && isset($j->originals[1]), 'Lost comparison state during restart');
    unset($j);
    $journalText = file_get_contents("$out/progress.jsonl");
    check(is_string($journalText) && !str_contains($journalText, 'fixture-secret'), 'Download URL persisted');
    try {
        new ArchiveJournal($out, 'different-input');
        throw new LogicException('Accepted changed input');
    } catch (RuntimeException $e) {
        check(str_contains($e->getMessage(), 'Input or options changed'), 'Unexpected journal error');
    }
    check(MeemooArchiveSource::parseJob('[{"ExportJobId":12,"Status":"Completed","DownloadUrl":"fixture"}]', null)['id'] === '12', 'Immediate completion');
    check(MeemooArchiveSource::parseJob('{"ExportJobId":"12","Status":"Completed","ExpiryDate":"2000-01-01T00:00:00Z"}', '12')['status'] === 'Expired', 'Expiry');
    try {
        MeemooArchiveSource::parseJob('{"ExportJobId":"other","Status":"Completed"}', '12');
        throw new LogicException('Accepted unrelated job');
    } catch (ArchiveFailure) {}
    // Linked mode must never list a collection. Cache each completed link across failures and restarts.
    $single = new FixtureOai();
    $single->failures = ['asset-a' => 1, 'asset-b' => 3];
    $readIds = [];
    $read = static function (int $id) use (&$readIds): string {
        $readIds[] = $id;
        $base = 'https://fixture.invalid/connector/data/fixture/asset-';
        return match ($id) {
            1 => $base . "a\n\n" . $base . "b\n" . $base . 'a',
            2 => $base . 'c',
            3 => $base . 'outside',
            7 => $base . 'g',
            8 => 'https://fixture.invalid/data/unknown/asset-ignored',
            default => '',
        };
    };
    $linked = new ArchiveJournal("$root/links", 'links');
    $first = iterator_to_array($inventory->linked($linked, ['fixture' => $single], $read, 1), false);
    check($readIds === [1] && count($first) === 1 && $linked->linked[1] === 'oai_http_503', 'Partial linked lookup lost data');
    check($single->lookups === ['asset-a', 'asset-a', 'asset-b', 'asset-b', 'asset-b'], 'Unexpected targeted retries');
    unset($linked);
    $linked = new ArchiveJournal("$root/links", 'links');
    $second = iterator_to_array($inventory->linked($linked, ['fixture' => $single], $read, null), false);
    check($single->calls === count($single->lookups) && array_slice($single->lookups, 5) === ['asset-c', 'asset-outside', 'asset-g', 'asset-b'],
        'Listed an unrelated collection, followed an unknown link, or repeated a successful lookup');
    check(count($second) === 4 && $linked->linked[1] === '' && $linked->linked[3] === 'linked_resource_id_mismatch'
        && $linked->linked[4] === 'no_asset_link' && $linked->linked[8] === 'unknown_collection', 'Wrong link handling');
    check(iterator_to_array(ArchiveInventory::savedLinks($linked), false) === $second, 'Offline report lost linked inventory');
    $filtered = new ArchiveSnapshot($root, $replacement, false);
    foreach ($second as $row) {
        $filtered->add($row);
    }
    $filtered->add(array_replace($first[0], ['md5' => null, 'media' => 'missing']));
    $filtered->add(array_replace($first[0], ['md5' => md5('unknown'), 'media' => 'unknown']));
    $filtered->add(array_replace($first[0], ['md5' => md5('unrelated'), 'media' => 'wrong-archive-md5']));
    $filtered->add(array_replace($first[0], ['id' => 2, 'md5' => null, 'media' => 'archive-with-preview-in-rs']));
    $filtered->add(array_replace($first[0], ['md5' => md5('c'), 'media' => 'other-resource']));
    foreach (['ambiguous_resource', 'archive_not_confirmed', 'missing_or_ambiguous_media'] as $issue) {
        $filtered->add(array_replace($first[0], ['md5' => null, 'issue' => $issue, 'media' => $issue]));
    }
    $filtered->add(array_replace($first[0], ['id' => 99, 'media' => 'outside']));
    $onlyKnown = new FixtureExports();
    $onlyKnown->interrupt = $onlyKnown->expired = false;
    (new ArchiveQueue($filtered, $linked, $onlyKnown, $log, 0))->run(2, 100, null, false);
    check($onlyKnown->requests === ['a', 'b', 'c'], 'Exported an unmatched or replacement file');
    ArchiveReport::save($filtered, $linked);
    $reviews = array_column(table("$root/links/resources.tsv"), null, 'resource_id');
    check($reviews[3]['link_error'] === 'linked_resource_id_mismatch' && $reviews[3]['review'] === '1', 'Missing link error in report');

    $automaticTsv = file_get_contents("$root/links/file_checksums.tsv");
    $measurements = new ArchiveQueue($filtered, $linked, $onlyKnown, $log, 0);
    $measurements->run(2, 100, null, false, true);
    $requests = ['a', 'b', 'c', 'missing', 'unknown', 'wrong-archive-md5', 'archive-with-preview-in-rs'];
    check($onlyKnown->requests === $requests && $measurements->hadProblems, 'Manual measurement scope or failure status incorrect');
    ArchiveReport::save($filtered, $linked);
    check(file_get_contents("$root/links/file_checksums.tsv") === $automaticTsv, 'Manual evidence changed automatic receipt checksums');
    $manual = array_column(table("$root/links/review_candidates.tsv"), null, 'media');
    check($manual['missing']['verification'] === 'missing_preservation_md5' && $manual['missing']['measured_comparison'] === 'same_image'
        && $manual['unknown']['verification'] === 'unknown_checksum' && $manual['unknown']['download_check'] === 'matches_preservation_md5'
        && $manual['wrong-archive-md5']['verification'] === 'unknown_checksum' && $manual['wrong-archive-md5']['download_check'] === 'archive_md5_mismatch',
        'Lost the distinction between historical association, download integrity and pixel comparison');
    check($manual['unknown']['candidate_file_md5s'] === md5('a') . ',' . md5('b') && $manual['unknown']['chosen_file_md5'] === ''
        && $manual['unknown']['download_sha256'] === hash('sha256', 'unknown'), 'Manual review should present each candidate without selecting one');
    $preview = $manual['archive-with-preview-in-rs'];
    check($preview['measured_comparison'] === 'not_retained' && $preview['rs_image'] === ''
        && $preview['archive_image'] === md5('pixels-archive-with-preview-in-rs') && $preview['candidate_file_md5s'] === md5('c')
        && !$onlyKnown->reads, 'A local preview blocked the archive measurement or was used as the missing original');
    foreach (ArchiveJournal::lines("$root/links/meemoo.jsonl") as $item) {
        $evidence[$item['archive']['media']] = $item;
    }
    $unknown = $evidence['unknown'];
    check($unknown['input_receipt'] === null && array_column($unknown['candidate_receipts'], 'file_checksum') === [md5('a'), md5('b')]
        && $unknown['measurement']['pages'] === FixtureExports::measured('unknown')['pages']
        && $unknown['measurement']['image'] === $manual['unknown']['archive_image']
        && $evidence['missing']['comparison'] === 'archive_unverified', 'Incomplete review evidence or false verification');
    unset($measurements, $linked);
    $linked = new ArchiveJournal("$root/links", 'links');
    file_put_contents("$root/links/review_decisions.tsv", "operator's saved selection\n");
    (new ArchiveQueue($filtered, $linked, $onlyKnown, $log, 0))->run(2, 100, null, false, true);
    ArchiveReport::save($filtered, $linked);
    check($onlyKnown->requests === $requests && file_get_contents("$root/links/review_decisions.tsv") === "operator's saved selection\n",
        'Resuming a review repeated an export or changed the operator worksheet');

    // Resume an existing command journal with the connector's collection field and its list of values.
    $collections = ['key' => 'collection_field', 'values' => ['fixture', 'other']];
    $oaiConfig = ['url' => ''] + $config;
    $params = new ParameterBag([
        'collections' => $collections, 'oai_pmh_api' => $oaiConfig, 'offload_status_field' => ['key' => 'status'],
        'resourcespace_metadata_fields' => ['meemoo_asset_url' => 'asset_url'],
        'rest_api' => ['auth_url' => '', 'metadata_edit_url' => '', 'export_url' => '', 'credentials' => []],
        'override_certificate_authority' => false, 'ssl_certificate_authority_file' => '',
        'resourcespace_api' => ['url' => '', 'username' => 'fixture', 'key' => 'fixture'],
        'replacement_image_types' => [], 'all_image_types' => ['hpr'],
        'tmp_download_folder_path' => $root, 'tmp_download_folder_url' => '',
    ]);
    $rs = new class($params) extends ResourceSpace {
        public function getRawResourceFieldData($id, ?bool &$requestFailed = null): array
        {
            if ($id !== 1) {
                throw new UnexpectedValueException('private fixture message');
            }
            $requestFailed = false;
            return [['name' => 'asset_url', 'value' => '/data/fixture/asset-a']];
        }
    };
    $fingerprint = hash('sha256', serialize([hash('sha256', $tsv), hash('sha256', $json),
        array_values($collections), $oaiConfig, ['hpr']]));
    $journal = new ArchiveJournal("$root/command", hash('sha256', 'linked:asset_url:' . $fingerprint));
    $journal->record('links', 1, ['records' => [hash('sha256', "fixture\0asset-a") => $first[0]], 'error' => 'oai_http_503']);
    unset($journal);

    $command = new CommandTester(new BackfillMeemooChecksumsCommand($params, $rs));
    $args = ['input' => $root, 'directory' => "$root/command", '--via-resourcespace' => true, '--inventory-only' => true];
    check($command->execute(array_replace($args, ['--via-resourcespace' => false, '--measure-unmatched' => true])) === Command::INVALID,
        'Manual measurement must require explicit ResourceSpace links');
    check($command->execute($args + ['--resource-id' => '1']) === Command::SUCCESS, 'Failed to resume linked lookup: ' . $command->getDisplay());
    check($command->execute($args + ['--resource-id' => '99']) === Command::FAILURE
        && str_contains($command->getDisplay(), 'Requested resource is outside the input TSV.'), 'Original validation error was hidden');
    check($command->execute($args + ['--resource-id' => '2']) === Command::FAILURE
        && str_contains($command->getDisplay(), 'UnexpectedValueException')
        && !str_contains($command->getDisplay(), 'private fixture message'), 'Unsafe or missing external failure diagnostic');
    echo "Archive inventory, linked lookups, scope, resume, export and comparison tests passed.\n";
} finally {
    unset($j, $invalid, $reuse, $linked);
    // Only files in this freshly generated fixture directory.
    foreach (glob("$out/inventory-*") as $dir) {
        foreach (glob("$dir/*") as $file) {
            unlink($file);
        }
        rmdir($dir);
    }
    foreach ([$out, "$root/later", "$root/invalid", "$root/links", "$root/command", $root] as $dir) {
        foreach (glob("$dir/*") as $file) {
            unlink($file);
        }
        if (is_dir($dir)) {
            rmdir($dir);
        }
    }
}

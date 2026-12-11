<?php

declare(strict_types=1);

namespace App\Backfill;

use App\Util\XMLUtil;
use Phpoaipmh\ClientInterface;
use Phpoaipmh\Exception\HttpException;
use Phpoaipmh\Exception\MalformedResponseException;
use Phpoaipmh\Exception\OaipmhException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Read-only OAI inventory. Keep every version, including unexportable records for the report. */
#[Exclude]
final class ArchiveInventory
{
    public function __construct(
        private readonly array $config,
        private readonly string $directory,
        private readonly int $until,
        private readonly \Closure $log,
        private readonly ArchiveSnapshot $snapshot,
        private readonly array $retryDelays = [5, 20],
    ) {}

    /**
     * Read the connector's /data links as identifiers only. Never follow a URL supplied in a field.
     * A resource may have several archive versions. Keep successful lookups if another link fails.
     */
    public function linked(ArchiveJournal $journal, array $clients, \Closure $readLinks, ?int $only): \Generator
    {
        // Give untouched resources a turn even if the same few links keep failing.
        $ids = $only === null
            ? array_keys(array_diff_key($this->snapshot->resources, $journal->linked) + array_filter($journal->linked))
            : [$only];
        $attempted = $consecutiveFailures = 0;
        foreach ($ids as $id) {
            if (($journal->linked[$id] ?? null) === '') {
                continue;
            }
            ++$attempted;
            if ($attempted === 1 || $attempted % 100 === 0) {
                ($this->log)("Reading ResourceSpace links and OAI records. Resource $id, $attempted checked this run.");
            }
            $previous = $journal->detail('links', $id);
            $records = $previous['records'] ?? [];
            $failures = [];
            try {
                $raw = trim($readLinks($id));
            } catch (ArchiveFailure $e) {
                $raw = '';
                $failures[] = $e->getMessage();
            }
            if ($raw === '' && !$failures) {
                $failures[] = 'no_asset_link';
            }
            foreach (array_unique(preg_split('/\s+/', $raw, -1, PREG_SPLIT_NO_EMPTY)) as $link) {
                $path = parse_url($link, PHP_URL_PATH);
                if (!is_string($path) || !preg_match('~/data/([^/]+)/([^/]+)/?$~D', $path, $parts)) {
                    $failures[] = 'invalid_asset_link';
                    continue;
                }
                $collection = rawurldecode($parts[1]);
                $identifier = rawurldecode($parts[2]);
                if (!isset($clients[$collection])) {
                    $failures[] = 'unknown_collection';
                    continue;
                }
                $key = hash('sha256', $collection . "\0" . $identifier);
                if (isset($records[$key])) {
                    continue;
                }
                try {
                    $response = $this->request($clients[$collection], 'GetRecord', [
                        'identifier' => $identifier, 'metadataPrefix' => $this->config['metadata_prefix'],
                    ]);
                    $record = $response->GetRecord->record ?? null;
                    if ($record === null || count($record) !== 1 || trim((string) $record->header->identifier) !== $identifier
                        || (string) $record->header['status'] === 'deleted') {
                        $failures[] = 'invalid_linked_record';
                        continue;
                    }
                    $rows = iterator_to_array($this->extract($collection, $record, $id), false);
                    if (count($rows) !== 1) {
                        $failures[] = 'linked_resource_id_mismatch';
                        continue;
                    }
                    $records[$key] = $rows[0];
                } catch (\Exception $e) {
                    $failures[] = $e instanceof HttpException ? 'oai_http_' . (int) $e->getCode() : 'oai_record_failed';
                }
            }
            $error = implode(',', array_unique($failures));
            $journal->record('links', $id, ['records' => $records, 'error' => $error]);
            if ($error !== '') {
                ($this->log)("Resource $id linked inventory incomplete ($error).");
            }
            $connectionFailure = !$records && (preg_match('/oai_http_(?:0|401|403|408|429|5\d\d)\b/', $error)
                || $error === 'rs_fields_unavailable');
            $consecutiveFailures = $connectionFailure ? $consecutiveFailures + 1 : 0;
            if ($consecutiveFailures >= 5) {
                ($this->log)('Paused discovery after five consecutive connection failures. Resume to check remaining resources.');
                break;
            }
        }
        yield from self::savedLinks($journal);
    }

    /** Include earlier targeted runs, also when rebuilding a report without any new requests. */
    public static function savedLinks(ArchiveJournal $journal): \Generator
    {
        foreach ($journal->linked as $id => $error) {
            foreach ($journal->detail('links', $id)['records'] as $record) {
                yield $record;
            }
        }
    }

    /** Successful windows are immutable within this run. No resumption tokens are stored. */
    public function collect(string $collection, ClientInterface $client): \Generator
    {
        $dir = $this->directory . '/inventory-' . hash('sha256', $collection);
        if (!is_dir($dir) && !mkdir($dir, 0700)) {
            throw new \RuntimeException('Cannot create inventory directory.');
        }
        $bounds = $dir . '/bounds.json';
        if (!is_file($bounds)) {
            $info = $this->request($client, 'Identify', [])->Identify;
            $precision = (string) $info->granularity;
            $start = (string) $info->earliestDatestamp;
            if (!in_array($precision, ['YYYY-MM-DD', 'YYYY-MM-DDThh:mm:ssZ'], true)
                || !preg_match('/^\d{4}-\d\d-\d\d(?:T\d\d:\d\d:\d\dZ)?$/D', $start)) {
                throw new \RuntimeException('Invalid OAI date bounds.');
            }
            $first = (new \DateTimeImmutable($start, new \DateTimeZone('UTC')))->getTimestamp();
            ArchiveJournal::write($bounds, json_encode([$first, $precision === 'YYYY-MM-DD' ? 86400 : 1], JSON_THROW_ON_ERROR));
        }
        [$first, $step] = json_decode(file_get_contents($bounds), true, flags: JSON_THROW_ON_ERROR);
        $end = $this->until - $this->until % $step;
        if ($first > $end) {
            throw new \RuntimeException('Archive starts after the inventory cutoff.');
        }
        // Some repositories advertise the start of the calendar. Use wider windows for old dates.
        for ($from = $first; $from <= $end; $from = $to + $step) {
            $span = $from < 0 ? 36525 : ($from < 946684800 ? 3650 : 31);
            $to = min($end, $from + 86400 * $span - $step);
            yield from $this->window($client, $collection, $dir, $from, $to, $step);
        }
    }

    private function window(ClientInterface $client, string $collection, string $dir, int $from, int $to, int $step): \Generator
    {
        $path = "$dir/$from-$to.jsonl";
        $format = $step === 1 ? 'Y-m-d\TH:i:s\Z' : 'Y-m-d';
        $dates = ['from' => gmdate($format, $from), 'until' => gmdate($format, $to)];
        if (!is_file($path) && !is_file("$path.split")) {
            ($this->log)("OAI $collection {$dates['from']} .. {$dates['until']}");
            try {
                $split = !$this->readWindow($client, $collection, $dates, $path);
            } catch (HttpException $e) {
                if ((int) $e->getCode() !== 404 || trim((string) $e->getBody()) !== '') {
                    throw $e;
                }
                $split = true;
            }
            if ($split) {
                if ($from === $to) {
                    throw new \RuntimeException("Incomplete OAI window at {$dates['from']}.");
                }
                ArchiveJournal::write("$path.split", "split\n");
                if (is_file("$path.part")) {
                    unlink("$path.part");
                }
            }
        }
        if (is_file("$path.split")) {
            $middle = $from + intdiv($to - $from, 2 * $step) * $step;
            yield from $this->window($client, $collection, $dir, $from, $middle, $step);
            yield from $this->window($client, $collection, $dir, $middle + $step, $to, $step);
            return;
        }
        yield from ArchiveJournal::lines($path);
    }

    private function request(ClientInterface $client, string $verb, array $params): \SimpleXMLElement
    {
        // The shared adapter can print a request URL on errors. Keep tokens out of redirected logs.
        for ($attempt = 0; ; ++$attempt) {
            ob_start();
            try {
                return $client->request($verb, $params);
            } catch (HttpException|MalformedResponseException $e) {
                $code = (int) $e->getCode();
                if (!isset($this->retryDelays[$attempt]) || ($e instanceof HttpException
                    && !in_array($code, [0, 408, 429], true) && $code < 500)) {
                    throw $e;
                }
            } finally {
                ob_end_clean();
            }
            $delay = $this->retryDelays[$attempt];
            ($this->log)("Temporary OAI $verb failure (code $code). Retrying in $delay seconds.");
            sleep($delay);
        }
    }

    /** Publish only a fully paginated window. Split and retry on the archive's known pagination errors. */
    private function readWindow(ClientInterface $client, string $collection, array $dates, string $path): bool
    {
        $file = ArchiveJournal::open("$path.part", 'wb');
        $seen = [];
        $count = 0;
        $total = null;
        $params = ['metadataPrefix' => $this->config['metadata_prefix']] + $dates;
        try {
            while (true) {
                try {
                    $page = $this->request($client, 'ListRecords', $params)->ListRecords;
                } catch (OaipmhException $e) {
                    if ($e->getOaiErrorCode() === 'noRecordsMatch' && !$seen) {
                        break;
                    }
                    if (in_array($e->getOaiErrorCode(), ['noRecordsMatch', 'badResumptionToken'], true)) {
                        return false;
                    }
                    throw $e;
                }
                if (!isset($page->record)) {
                    throw new \RuntimeException('Empty OAI page without noRecordsMatch.');
                }
                foreach ($page->record as $record) {
                    ++$count;
                    if ($count % 1000 === 0) {
                        ($this->log)("OAI $collection $count records read in this window");
                    }
                    if ((string) $record->header['status'] === 'deleted') {
                        continue;
                    }
                    foreach ($this->extract($collection, $record) as $row) {
                        ArchiveJournal::put($file, json_encode($row, JSON_THROW_ON_ERROR) . "\n");
                    }
                }
                if (isset($page->resumptionToken['completeListSize'])) {
                    $size = (string) $page->resumptionToken['completeListSize'];
                    if (!ctype_digit($size) || ($total !== null && $total !== (int) $size)) {
                        return false;
                    }
                    $total = (int) $size;
                }
                $token = (string) $page->resumptionToken;
                if (trim($token) === '') {
                    break;
                }
                if (isset($seen[$token])) {
                    return false;
                }
                $seen[$token] = true;
                $params = ['resumptionToken' => $token];
            }
            if ($total !== null && $total !== $count) {
                return false;
            }
            if (!fflush($file)) {
                throw new \RuntimeException('Could not flush inventory.');
            }
        } finally {
            fclose($file);
        }
        ArchiveJournal::publish($path);
        return true;
    }

    private function extract(string $collection, \SimpleXMLElement $record, ?int $only = null): \Generator
    {
        $asset = trim((string) $record->header->identifier);
        if ($asset === '' || !isset($record->metadata)) {
            throw new \RuntimeException('OAI record missing identifier or metadata.');
        }
        $c = $this->config;
        $xml = $record->metadata->children($c['namespace'], true);
        if (!count($xml)) {
            return;
        }
        $values = static function (string $path) use ($xml): array {
            $nodes = @$xml->xpath($path);
            if ($nodes === false || $nodes === null) {
                throw new \RuntimeException('Invalid archive XPath or missing namespace.');
            }
            return array_values(array_unique(array_map(static fn ($v) => trim((string) $v), $nodes)));
        };
        $ids = $values($c['resource_data_xpath'] . '/' . $c['resourcespace_id']);
        $wanted = array_filter($ids, fn ($id) => ctype_digit($id)
            && array_key_exists((int) $id, $this->snapshot->resources) && ($only === null || (int) $id === $only));
        if (!$wanted) {
            return;
        }
        $media = $values($c['media_id_xpath']);
        $status = $values($c['archive_status_xpath']);
        $md5 = XMLUtil::preservationMd5($xml, $c['archive_md5_xpath'] ?? XMLUtil::PRESERVATION_MD5_XPATH);
        $issue = match (true) {
            count($ids) !== 1 => 'ambiguous_resource',
            count($status) !== 1 || !in_array($status[0], $c['completed_status'], true) => 'archive_not_confirmed',
            count($media) !== 1 || $media[0] === '' => 'missing_or_ambiguous_media',
            default => '',
        };
        $details = [
            'harvested_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'datestamp' => (string) $record->header->datestamp,
            'archive_status' => $status,
            'media_ids' => $media,
            'fields' => ArchiveMetadata::xmlFields(dom_import_simplexml($record)),
        ];
        foreach ($wanted as $id) {
            yield ['id' => (int) $id, 'collection' => $collection, 'asset' => $asset,
                'media' => count($media) === 1 ? $media[0] : '', 'md5' => $md5, 'issue' => $issue, 'oai' => $details];
        }
    }
}

<?php

declare(strict_types=1);

// Replace only the connection boundary; the command's harvest, splitting, record
// validation, finalization and cursor decisions run unchanged against local fixtures.
namespace App\Util {
    final class OaiPmhApiUtil
    {
        public static array $endpoints = [];

        public static function connect($restApi, $config, $collection, $overrideCa, $caFile, &$granularity = null): ?\Phpoaipmh\Endpoint
        {
            $granularity = \Phpoaipmh\Granularity::DATE_AND_TIME;
            return self::$endpoints[$collection];
        }
    }
}

namespace {
    require dirname(__DIR__) . '/vendor/autoload.php';

    use App\Command\ProcessOffloadedResourcesCommand;
    use App\ResourceSpace\ResourceSpace;
    use App\Util\OaiPmhApiUtil;
    use App\Util\RestApi;
    use Doctrine\DBAL\DriverManager;
    use Doctrine\ORM\EntityManager;
    use Doctrine\ORM\ORMSetup;
    use Phpoaipmh\Endpoint;
    use Phpoaipmh\Exception\HttpException;
    use Phpoaipmh\Exception\OaipmhException;
    use Phpoaipmh\RecordIteratorInterface;
    use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

    const ARCHIVED_MD5 = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    final class FixtureRecords implements RecordIteratorInterface, IteratorAggregate
    {
        private int $retrieved = 0;

        public function __construct(
            private array $records = [],
            private ?Throwable $failure = null,
            private ?int $advertisedTotal = null,
            private string $token = ''
        ) {}

        public function getIterator(): Traversable
        {
            foreach ($this->records as $record) {
                $this->retrieved++;
                yield $record;
            }
            if ($this->failure !== null) {
                throw $this->failure;
            }
        }

        public function getClient() { throw new LogicException('No network client in this test.'); }
        public function getNumRequests() { return 1; }
        public function getNumRetrieved() { return $this->retrieved; }
        public function getResumptionToken() { return $this->token; }
        public function getExpirationDate() { return null; }
        public function getTotalRecordCount() { return $this->advertisedTotal; }
    }

    final class FixtureEndpoint extends Endpoint
    {
        public array $requests = [];

        public function __construct(private Closure $respond) {}
        public array $linked = [];
        public function getRecord($identifier, $metadataPrefix)
        {
            if (!isset($this->linked[$identifier])) {
                throw new RuntimeException('Unknown fixture record.');
            }
            return new SimpleXMLElement('<OAI-PMH><GetRecord>' . preg_replace('/<\?xml[^>]*\?>/', '', $this->linked[$identifier]->asXML())
                . '</GetRecord></OAI-PMH>');
        }

        public function listRecords($metadataPrefix, $from = null, $until = null, $set = null, $resumptionToken = null)
        {
            $this->requests[] = [$from->format('Y-m-d H:i:s'), $until->format('Y-m-d H:i:s')];
            return ($this->respond)($from, $until);
        }
    }

    final class FixtureResourceSpace extends ResourceSpace
    {
        public array $metadata = [];
        public array $replaced = [];
        public array $failedWrites = [];
        public array $ignoredWrites = [];
        public array $failedReads = [];
        public int $metadataReads = 0;
        public ?Closure $searchResponse = null;

        public function __construct(array $ids)
        {
            (new ReflectionProperty(ResourceSpace::class, 'allImageTypes'))->setValue($this, ['hpr']);
            foreach ($ids as $id) {
                $this->metadata[$id] = [
                    'status' => 'pending', 'originalfilename' => $id . '.tif', 'md5checksum' => ARCHIVED_MD5,
                    'publisher' => 'FOMU', 'offload_time' => '2026-08-25 12:00:00',
                ];
            }
        }

        public function getRawResourceFieldData($id, ?bool &$requestFailed = null): mixed
        {
            $this->metadataReads++;
            $requestFailed = isset($this->failedReads[$id]);
            return $this->metadata[$id] ?? null;
        }

        public function getResourceFieldDataAsAssocArray($data): array { return $data; }
        public function getFileModified(int $id): ?int { return 1; }
        public function getResourceUrl($id, $extension): mixed { throw new LogicException('This fixture has no downloadable original.'); }
        public function getAllResources($search): mixed { return $this->getResourcesChunk($search, 0, PHP_INT_MAX)['data']; }
        public function getResourceMetadataIfFieldContains($id, $fieldName, $filter, ?bool &$requestFailed = null): ?array
        {
            $data = $this->getRawResourceFieldData($id, $requestFailed);
            return !$requestFailed && in_array($data[$fieldName] ?? '', $filter, true) ? $data : null;
        }

        public function updateFieldVerified($id, $field, $value, $attempts = 3): bool
        {
            if (isset($this->failedWrites[$id][$field])) {
                return false;
            }
            if (isset($this->ignoredWrites[$id][$field])) {
                return true;
            }
            $this->metadata[$id][$field] = $value;
            return true;
        }

        public function updateErrorVerified($id, $field, string $value, $currentValue = '', bool $prependTimestamp = false, int $attempts = 3): bool
        {
            $this->metadata[$id][$field] = $value;
            return true;
        }

        public function getOriginalFileMd5($id, string $extension, bool $requireValidImage = false): ?string
        {
            throw new LogicException('An unchanged fixture file should not be downloaded.');
        }

        public function replaceOriginal($id, $originalFilename, $entityManager, ?callable $verifyCurrentOriginal = null): array
        {
            if ($verifyCurrentOriginal !== null && ($error = $verifyCurrentOriginal()) !== null) {
                return ['status' => false, 'message' => $error];
            }
            $this->replaced[] = (string) $id;
            $this->metadata[$id]['originalfilename'] = $id . 'hpr_' . pathinfo($originalFilename, PATHINFO_FILENAME) . '.jpg';
            return ['status' => true, 'message' => 'Fixture replacement verified.'];
        }

        public function getResourcesChunk($search, $offset, $count): ?array
        {
            preg_match('/"publisher:([^"]+)" "status:([^"]+)"/', urldecode($search), $matches);
            check(count($matches) === 3, 'Unexpected snapshot search.');
            $rows = [];
            foreach ($this->metadata as $id => $metadata) {
                if ($metadata['publisher'] === $matches[1] && $metadata['status'] === $matches[2]) {
                    $rows[] = ['ref' => $id];
                }
            }
            usort($rows, fn($a, $b) => $a['ref'] <=> $b['ref']);
            $page = ['total' => count($rows), 'data' => array_slice($rows, $offset, $count)];
            return $this->searchResponse === null ? $page : ($this->searchResponse)($page, $offset);
        }
    }

    function check(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    function property(object $object, string $name, mixed $value): void
    {
        (new ReflectionProperty($object, $name))->setValue($object, $value);
    }

    function value(object $object, string $name): mixed
    {
        return (new ReflectionProperty($object, $name))->getValue($object);
    }

    function invoke(object $object, string $method, mixed ...$args): mixed
    {
        return (new ReflectionMethod($object, $method))->invoke($object, ...$args);
    }

    function record(string $id, string $status = 'completed', string $md5 = ARCHIVED_MD5, ?string $asset = null): SimpleXMLElement
    {
        $asset ??= 'asset-' . $id;
        return new SimpleXMLElement('<record><header><identifier>' . $asset . '</identifier></header>'
            . '<metadata><f:fixture xmlns:f="urn:fixture"><resource_id>' . $id . '</resource_id>'
            . '<media>media-' . $asset . '</media><status>' . $status . '</status>'
            . '<checksum>' . $md5 . '</checksum></f:fixture></metadata></record>');
    }

    function fixtureCommand(array $ids): array
    {
        $command = (new ReflectionClass(ProcessOffloadedResourcesCommand::class))->newInstanceWithoutConstructor();
        $rs = new FixtureResourceSpace($ids);
        $fields = [
            'offload_error' => 'error', 'meemoo_asset_url' => 'asset_url', 'meemoo_image_url' => 'image_url',
            'offload_timestamp_resource' => 'offload_time',
        ];
        $statuses = ['key' => 'status', 'values' => [
            'offload' => 'ready', 'offload_pending' => 'pending', 'offload_failed' => 'failed',
            'offloaded' => 'offloaded', 'offload_but_keep_original' => 'ready_keep',
            'offload_pending_but_keep_original' => 'pending_keep',
            'offload_failed_but_keep_original' => 'failed_keep', 'offloaded_but_keep_original' => 'offloaded_keep',
            'offloaded_now_delete_original' => 'offloaded_delete',
        ]];
        $params = new ParameterBag([
            'override_certificate_authority' => false, 'ssl_certificate_authority_file' => '',
            'oai_pmh_api' => [
                'metadata_prefix' => 'mets', 'namespace' => 'f',
                'resource_data_xpath' => '.', 'resourcespace_id' => 'resource_id',
                'media_id_xpath' => 'media', 'archive_status_xpath' => 'status', 'archive_md5_xpath' => 'checksum',
                'completed_status' => ['completed'],
            ],
        ]);
        foreach ([
            'params' => $params, 'resourceSpace' => $rs, 'offloadStatusField' => $statuses,
            'resourceSpaceMetadataFields' => $fields, 'deleteOriginals' => true,
            'connectorUrl' => 'https://fixture.invalid/', 'verbose' => true, 'dryRun' => false,
            'entityManager' => (new ReflectionClass(EntityManager::class))->newInstanceWithoutConstructor(),
            'restApi' => (new ReflectionClass(RestApi::class))->newInstanceWithoutConstructor(),
            'resourcesProcessed' => [], 'resourcesSeen' => [], 'resourceArchiveStatuses' => [],
            'observedArchiveStatuses' => [], 'md5VerifiedResourceIds' => [], 'resourceChecksumMismatches' => [],
            'knownOffloadChecksumsByResource' => array_fill_keys($ids, [ARCHIVED_MD5 => []]),
        ] as $name => $item) {
            property($command, $name, $item);
        }
        return [$command, $rs];
    }

    function runHarvest(object $command, array $endpoints, string $from, string $until): string
    {
        OaiPmhApiUtil::$endpoints = $endpoints;
        ob_start();
        try {
            invoke($command, 'processOaiPmhApi', array_keys($endpoints),
                new DateTime($from, new DateTimeZone('UTC')), new DateTime($until, new DateTimeZone('UTC')));
            return ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    function snapshot(object $command): ?array
    {
        ob_start();
        try {
            return invoke($command, 'snapshotOutstandingUploads', ['FOMU'], 'publisher');
        } finally {
            ob_end_clean();
        }
    }

    function reconcileCursor(object $command, ?array $expected, ?string &$log = null): bool
    {
        ob_start();
        try {
            property($command, 'allExpectedUploadsFinalized', invoke(
                $command, 'verifyAllExpectedUploadsFinalized', $expected, ['FOMU'], 'publisher'
            ));
            return invoke($command, 'shouldAdvanceLastProcessedTimestamp');
        } finally {
            $log = ob_get_clean();
        }
    }

    function harvestWithGap(object $command, array $records): void
    {
        $endpoint = new FixtureEndpoint(fn() => new FixtureRecords($records, new HttpException('failure', 'HTTP 500', 500)));
        runHarvest($command, ['FOMU' => $endpoint], '2026-08-26 00:00:00', '2026-08-26 00:00:00');
    }

    $tests = [];

    $tests['late missing, unfinished and mismatching deliveries stay Pending and warn only once'] = function (): void {
        [$command, $rs] = fixtureCommand(['1901', '1902', '1903', '1904']);
        property($command, 'pendingProcessingGraceSeconds', 720 * 3600);
        $rs->metadata['1902']['status'] = 'pending_keep';
        foreach ($rs->metadata as &$meta) {
            $meta['offload_time'] = gmdate(DATE_ATOM, time() - 50 * 86400);
        }
        unset($meta);
        $rs->metadata['1904']['offload_time'] = gmdate(DATE_ATOM, time() - 86400);
        $endpoint = new FixtureEndpoint(fn() => new FixtureRecords([record('1902', 'in_progress'), record('1903', 'completed', str_repeat('b', 32))]));
        runHarvest($command, ['FOMU' => $endpoint], '2026-08-26 00:00:00', '2026-08-26 00:00:00');
        ob_start();
        invoke($command, 'processMissingResources', ['FOMU'], 'publisher');
        $log = ob_get_clean();
        check(substr_count($log, 'WARNING at resource') === 3 && !value($command, 'processError')
            && !isset($rs->metadata['1904']['error']), 'Only overdue deliveries should receive a warning.');
        foreach (['1901' => 'pending', '1902' => 'pending_keep', '1903' => 'pending'] as $id => $status) {
            check($rs->metadata[$id]['status'] === $status && str_contains($rs->metadata[$id]['error'], 'after 30 days.')
                && str_contains($log, 'WARNING at resource ' . $id . ': ' . $rs->metadata[$id]['error']),
                'The log and ResourceSpace must show the same 30-day warning while the resource stays Pending.');
            $rs->metadata[$id]['error'] = '2026-10-01 12:00:00 - ' . $rs->metadata[$id]['error'];
        }
        ob_start();
        invoke($command, 'processMissingResources', ['FOMU'], 'publisher');
        check(!str_contains(ob_get_clean(), 'WARNING at resource'), 'The timestamped warning must remain quiet on the next run.');
        $late = new FixtureEndpoint(fn() => new FixtureRecords([record('1902')]));
        runHarvest($command, ['FOMU' => $late], '2026-10-15 00:00:00', '2026-10-15 00:00:00');
        check($rs->metadata['1902']['status'] === 'offloaded_keep' && $rs->metadata['1902']['error'] === ''
            && isset($rs->metadata['1902']['asset_url']), 'A valid late confirmation must link the file and clear the old warning.');
    };

    $tests['only the outstanding file can close a new delivery even with old archive links'] = function (): void {
        [$command, $rs] = fixtureCommand(['1905']);
        $rs->metadata['1905']['status'] = 'pending_keep';
        $current = str_repeat('b', 32);
        $rs->metadata['1905']['md5checksum'] = $current;
        $rs->metadata['1905']['asset_url'] = "https://fixture.invalid/data/FOMU/older\n\nhttps://fixture.invalid/data/FOMU/newer";
        property($command, 'awaitingConfirmation', [1905 => [$current => 1000]]);
        property($command, 'knownOffloadChecksumsByResource', [1905 => [ARCHIVED_MD5 => [], $current => ['file_state' => 'pending']]]);
        property($command, 'pendingProcessingGraceSeconds', 720 * 3600);
        $db = DriverManager::getConnection(['driver' => 'sqlite3', 'memory' => true]);
        $db->executeStatement('CREATE TABLE file_checksums (resource_id INT, file_checksum CHAR(32), uploaded_at BIGINT, file_state VARCHAR(16))');
        $db->insert('file_checksums', ['resource_id' => 1905, 'file_checksum' => $current, 'uploaded_at' => 1000, 'file_state' => 'pending']);
        property($command, 'entityManager', new EntityManager($db, ORMSetup::createAttributeMetadataConfiguration([], true)));
        $endpoint = new FixtureEndpoint(fn() => new FixtureRecords([record('1905', 'completed', ARCHIVED_MD5, 'older')]));
        runHarvest($command, ['FOMU' => $endpoint], '2026-08-26 00:00:00', '2026-08-26 00:00:00');
        check($rs->metadata['1905']['status'] === 'pending_keep' && !isset($rs->metadata['1905']['image_url']),
            'An older completed version must not link or close a newer delivery.');
        $endpoint->linked['older'] = record('1905', 'completed', ARCHIVED_MD5, 'older');
        $endpoint->linked['newer'] = record('1905', 'completed', $current, 'newer');
        ob_start();
        invoke($command, 'processMissingResources', ['FOMU'], 'publisher');
        ob_end_clean();
        check($rs->metadata['1905']['status'] === 'offloaded_keep' && str_ends_with($rs->metadata['1905']['image_url'], 'media-newer')
            && $db->fetchOne('SELECT file_state FROM file_checksums') === 'archived',
            'An existing link outside the date window must pass the normal ID, MD5 and completion checks before clearing its receipt.');

        // Model a successful new delivery whose Pending write failed before the processor ran.
        $db->executeStatement("UPDATE file_checksums SET file_state = 'pending', uploaded_at = 2000");
        property($command, 'awaitingConfirmation', [1905 => [$current => 2000]]);
        $rs->metadata['1905']['error'] = 'Could not write Pending.';
        $rs->metadata['1905']['md5checksum'] = ARCHIVED_MD5;
        $confirmed = new FixtureEndpoint(fn() => new FixtureRecords([record('1905', 'completed', $current, 'newer')]));
        runHarvest($command, ['FOMU' => $confirmed], '2026-10-15 00:00:00', '2026-10-15 00:00:00');
        check($rs->metadata['1905']['offload_time'] === gmdate('Y-m-d\TH:i:s\Z', 2000)
            && $rs->metadata['1905']['md5checksum'] === $current && $rs->metadata['1905']['error'] === ''
            && $db->fetchOne('SELECT file_state FROM file_checksums') === 'archived',
            'A receipt must repair stale ResourceSpace fields even when they still describe the previous delivery.');
    };

    $tests['broken second preserves parent records and processes both halves'] = function (): void {
        [$command, $rs] = fixtureCommand(['101', '102', '103']);
        $endpoint = new FixtureEndpoint(function ($from, $until) {
            $a = (int) $from->format('s');
            $b = (int) $until->format('s');
            return match ([$a, $b]) {
                [0, 3] => new FixtureRecords([record('101')], new HttpException('', 'Empty 404', 404)),
                [0, 1], [0, 0] => new FixtureRecords([], new HttpException('', 'Empty 404', 404)),
                [1, 1] => new FixtureRecords([record('102')]),
                [2, 3] => new FixtureRecords([record('102'), record('103')]),
                default => throw new LogicException('Unexpected interval.'),
            };
        });
        $log = runHarvest($command, ['FOMU' => $endpoint], '2026-08-26 08:17:00', '2026-08-26 08:17:03');
        check(count($endpoint->requests) === 5, 'Both sibling branches must be attempted.');
        check($rs->replaced === ['101', '102', '103'], 'Partial parent records must survive; retries must not duplicate processing. ' . $log);
        foreach ($rs->metadata as $metadata) {
            check($metadata['status'] === 'offloaded', 'Every known upload should be finalized despite the gap.');
        }
        check(value($command, 'processError') && value($command, 'coverageError'), 'The gap must remain an explicit failure.');
        check(!invoke($command, 'shouldAdvanceLastProcessedTimestamp'), 'Finding records without an independent upload reconciliation must not advance the cursor.');
        check(str_contains($log, '2026-08-26T08:17:00Z') && str_contains($log, 'cannot be split any further'), 'Log must identify the broken second.');
        check(str_contains($log, 'continuing with 3 distinct'), 'Log must explain partial collection processing.');
    };

    $tests['a failed page does not block later days or collections'] = function (): void {
        [$command, $rs] = fixtureCommand(['201', '202', '203']);
        $endpoint = new FixtureEndpoint(fn($from, $until) => $from->format('d') === '26'
            ? new FixtureRecords([record('201')], new HttpException('unavailable', 'HTTP 500', 500))
            : new FixtureRecords([record('202')]));
        $other = new FixtureEndpoint(fn() => new FixtureRecords([record('203')]));
        $log = runHarvest($command, ['FOMU' => $endpoint, 'MOMU' => $other], '2026-08-26 23:59:59', '2026-08-27 00:00:00');
        check(count($endpoint->requests) === 2 && count($other->requests) === 2, 'Later days and collections must still be requested.');
        check($rs->replaced === ['201', '202', '203'], 'Records from the failed page, later day and next collection must all finalize.');
        check(str_contains($log, 'HTTP 500'), 'The original API failure must stay visible.');
        check(!invoke($command, 'shouldAdvanceLastProcessedTimestamp'), 'A non-retryable API error must preserve the cursor.');
    };

    $tests['fully recovered pagination can advance without duplicate replacements'] = function (): void {
        [$command, $rs] = fixtureCommand(['301', '302']);
        $endpoint = new FixtureEndpoint(fn($from, $until) => $from < $until
            ? new FixtureRecords([record('301')], new OaipmhException('badResumptionToken', 'Broken pagination'))
            : new FixtureRecords([record($from->format('s') === '00' ? '301' : '302')]));
        runHarvest($command, ['FOMU' => $endpoint], '2026-08-26 00:00:00', '2026-08-26 00:00:01');
        check($rs->replaced === ['301', '302'], 'Parent/child duplicate must be processed once.');
        check(!value($command, 'coverageError') && !value($command, 'processError'), 'A completely recovered retry is successful.');
        check(invoke($command, 'shouldAdvanceLastProcessedTimestamp'), 'Complete coverage permits cursor advancement.');
        property($command, 'dryRun', true);
        check(!invoke($command, 'shouldAdvanceLastProcessedTimestamp'), 'Dry runs must not advance the cursor.');
        property($command, 'dryRun', false);
        property($command, 'resourceIdFilter', 301);
        check(!invoke($command, 'shouldAdvanceLastProcessedTimestamp'), 'Targeted repairs must not advance the global cursor.');
    };

    $tests['malformed records do not suppress later valid records'] = function (): void {
        [$command, $rs] = fixtureCommand(['401']);
        $endpoint = new FixtureEndpoint(fn() => new FixtureRecords([
            new SimpleXMLElement('<record><header><identifier>broken</identifier></header></record>'), record('401'),
        ]));
        $log = runHarvest($command, ['FOMU' => $endpoint], '2026-08-26 00:00:00', '2026-08-26 00:00:00');
        check($rs->replaced === ['401'], 'A malformed record must not terminate iteration.');
        check(str_contains($log, 'Invalid OAI-PMH record 1'), 'Malformed record must be logged.');
        check(!invoke($command, 'shouldAdvanceLastProcessedTimestamp'), 'Malformed records leave coverage unresolved.');
    };

    $tests['incomplete advertised totals and tokens retain received records'] = function (): void {
        foreach ([[2, ''], [1, 'unconsumed']] as [$total, $token]) {
            [$command, $rs] = fixtureCommand(['501']);
            $endpoint = new FixtureEndpoint(fn() => new FixtureRecords([record('501')], null, $total, $token));
            runHarvest($command, ['FOMU' => $endpoint], '2026-08-26 00:00:00', '2026-08-26 00:00:00');
            check($rs->replaced === ['501'], 'A complete individual record remains usable when pagination is incomplete.');
            check(!invoke($command, 'shouldAdvanceLastProcessedTimestamp'), 'Incomplete pagination must preserve the cursor.');
        }
    };

    $tests['unchanged files require a completed archive record with the uploaded MD5'] = function (): void {
        [$command, $rs] = fixtureCommand(['601', '602', '603', '604']);
        $endpoint = new FixtureEndpoint(fn() => new FixtureRecords([
            record('601', 'completed', str_repeat('b', 32)), record('602', 'in_progress'),
            record('603'), record('604'),
        ], new HttpException('failure', 'HTTP 500', 500)));
        runHarvest($command, ['FOMU' => $endpoint], '2026-08-26 00:00:00', '2026-08-26 00:00:00');
        check($rs->replaced === ['603', '604'], 'Completed records with matching upload MD5s must finalize without downloading current originals.');
        check($rs->metadata['601']['status'] === 'pending' && !isset($rs->metadata['601']['asset_url']), 'An unverified ID must never be linked.');
        check($rs->metadata['602']['status'] === 'pending', 'In-progress records must not be finalized.');
        check($rs->metadata['603']['status'] === 'offloaded', 'An unchanged original should complete normally.');
    };

    $tests['deduplication retains different statuses and assets for the same resource'] = function (): void {
        [$command, $rs] = fixtureCommand(['701']);
        $endpoint = new FixtureEndpoint(fn() => new FixtureRecords([
            record('701', 'in_progress'), record('701'), record('701', 'completed', ARCHIVED_MD5, 'second-asset'),
        ]));
        runHarvest($command, ['FOMU' => $endpoint], '2026-08-26 00:00:00', '2026-08-26 00:00:00');
        check($rs->replaced === ['701'], 'A later completed record must still finalize the resource once.');
        check(str_contains($rs->metadata['701']['asset_url'], 'asset-701') && str_contains($rs->metadata['701']['asset_url'], 'second-asset'), 'Distinct assets must not disappear during deduplication.');
    };

    $tests['an actual noRecordsMatch response is complete empty coverage'] = function (): void {
        [$command, $rs] = fixtureCommand([]);
        $endpoint = new FixtureEndpoint(fn() => new FixtureRecords([], new OaipmhException('noRecordsMatch', 'No records')));
        runHarvest($command, ['FOMU' => $endpoint], '2026-08-26 00:00:00', '2026-08-26 00:00:00');
        check(invoke($command, 'shouldAdvanceLastProcessedTimestamp'), 'Protocol-confirmed empty coverage must remain successful.');
        check($rs->replaced === [], 'An empty response must not touch ResourceSpace.');
    };

    $tests['all outstanding uploads finalized permits advancing despite an API gap'] = function (): void {
        [$command, $rs] = fixtureCommand(['801', '802']);
        $expected = snapshot($command);
        check(count($expected) === 2, 'Snapshot must contain both expected uploads.');
        harvestWithGap($command, [record('801'), record('802')]);
        check(reconcileCursor($command, $expected), 'All independently verified uploads must permit advancement despite the gap.');
        check(value($command, 'coverageError') && value($command, 'processError'), 'Advancement must not hide the API failure.');
        property($command, 'dryRun', true);
        check(!reconcileCursor($command, $expected), 'A dry run must never use the fallback to advance.');
        property($command, 'dryRun', false);
        property($command, 'resourceIdFilter', 801);
        check(!reconcileCursor($command, $expected), 'A targeted repair must never use the fallback to advance.');
    };

    $tests['a missing or in-progress upload prevents the fallback'] = function (): void {
        foreach ([[], [record('902', 'in_progress')]] as $extraRecords) {
            [$command, $rs] = fixtureCommand(['901', '902']);
            $expected = snapshot($command);
            harvestWithGap($command, array_merge([record('901')], $extraRecords));
            check($rs->metadata['901']['status'] === 'offloaded', 'Available uploads must still finalize.');
            check(!reconcileCursor($command, $expected), 'One unresolved expected upload must retain the cursor.');
        }
    };

    $tests['failed and falsely acknowledged status writes prevent the fallback'] = function (): void {
        foreach (['failedWrites', 'ignoredWrites'] as $propertyName) {
            [$command, $rs] = fixtureCommand(['1001']);
            $expected = snapshot($command);
            $rs->{$propertyName}['1001']['status'] = true;
            harvestWithGap($command, [record('1001')]);
            check(in_array('1001', value($command, 'resourcesProcessed'), true), 'The legacy found-record list is not finalization proof.');
            check(!reconcileCursor($command, $expected), 'A failed status update or incorrect success response must retain the cursor.');
        }
    };

    $tests['incomplete snapshots and unreadable final state prevent the fallback'] = function (): void {
        [$command, $rs] = fixtureCommand(['1101']);
        $rs->searchResponse = fn($page) => ['total' => $page['total'] + 1, 'data' => $page['data']];
        $expected = snapshot($command);
        check($expected === null, 'A truncated search must not become an empty or complete snapshot.');
        $rs->searchResponse = null;
        harvestWithGap($command, [record('1101')]);
        check(!reconcileCursor($command, $expected), 'Finalization cannot compensate for an incomplete initial inventory.');

        [$command, $rs] = fixtureCommand(['1102']);
        $expected = snapshot($command);
        harvestWithGap($command, [record('1102')]);
        $rs->failedReads['1102'] = true;
        check(!reconcileCursor($command, $expected), 'Finalization must be read back successfully.');
    };

    $tests['new uploads and changed offload identities retain the cursor'] = function (): void {
        foreach (['new_upload', 'changed_time'] as $change) {
            [$command, $rs] = fixtureCommand(['1201']);
            $expected = snapshot($command);
            harvestWithGap($command, [record('1201')]);
            if ($change === 'new_upload') {
                $rs->metadata['1202'] = [
                    'status' => 'pending', 'originalfilename' => '1202.tif', 'publisher' => 'FOMU',
                    'offload_time' => '2026-08-26 00:00:01',
                ];
            } else {
                $rs->metadata['1201']['offload_time'] = '2026-08-26 00:00:01';
            }
            check(!reconcileCursor($command, $expected), 'A changed or newly outstanding upload must retain the cursor.');
        }
    };

    $tests['unchanged kept originals complete on their recorded archive upload'] = function (): void {
        [$command, $rs] = fixtureCommand(['1301']);
        $rs->metadata['1301']['status'] = 'pending_keep';
        $currentMd5 = str_repeat('b', 32);
        $rs->metadata['1301']['md5'] = $currentMd5;
        property($command, 'knownOffloadChecksumsByResource', ['1301' => [ARCHIVED_MD5 => [], $currentMd5 => []]]);
        $expected = snapshot($command);
        harvestWithGap($command, [record('1301')]);
        check($rs->metadata['1301']['status'] === 'offloaded_keep', 'A completed known upload must finalize even when the current MD5 field differs.');
        check(reconcileCursor($command, $expected), 'The unchanged, retained original should permit cursor advancement.');
    };

    $tests['never uploaded validation failures do not count as outstanding uploads'] = function (): void {
        [$command, $rs] = fixtureCommand(['1401']);
        $rs->metadata['1402'] = [
            'status' => 'failed', 'originalfilename' => 'unsupported.mp4', 'publisher' => 'FOMU',
            'offload_time' => '', 'error' => 'Unsupported extension.',
        ];
        $expected = snapshot($command);
        check(array_keys($expected) === [1401], 'A never-uploaded validation failure belongs to the upload phase.');
        harvestWithGap($command, [record('1401')]);
        check(reconcileCursor($command, $expected), 'Unsent files must not prevent completion of all actual uploads.');
    };

    $tests['paginated snapshots account for more than one page and reject repeated rows'] = function (): void {
        [$command, $rs] = fixtureCommand(array_map('strval', range(2001, 2501)));
        check(count(snapshot($command)) === 501, 'All pages must be included in the expected-upload inventory.');
        $rs->searchResponse = function ($page, $offset) {
            if ($offset > 0 && $page['data'] !== []) {
                $page['data'][0]['ref'] = 2001;
            }
            return $page;
        };
        check(snapshot($command) === null, 'Repeated rows must not conceal a missing expected resource.');
    };

    $tests['retained-original mode verifies final metadata without downloading the current file'] = function (): void {
        [$command, $rs] = fixtureCommand(['1501']);
        property($command, 'deleteOriginals', false);
        $expected = snapshot($command);
        harvestWithGap($command, [record('1501')]);
        check($rs->replaced === [] && reconcileCursor($command, $expected), 'A correctly archived retained file should permit advancement.');
        $rs->metadata['1501']['originalfilename'] = 'different-filename.tif';
        check(!reconcileCursor($command, $expected), 'The expected filename must still be present at the final check.');
    };

    $tests['an empty final queue alone is not proof of processing'] = function (): void {
        [$command, $rs] = fixtureCommand(['1601']);
        $expected = snapshot($command);
        harvestWithGap($command, []);
        $rs->metadata['1601']['status'] = 'offloaded';
        check(snapshot($command) === [], 'The resource has disappeared from the outstanding queue.');
        check(!reconcileCursor($command, $expected), 'A manual status change cannot stand in for checksum-verified processing evidence.');
    };

    $tests['both completion modes accept an unchanged original'] = function (): void {
        foreach ([true, false] as $keepOriginal) {
            [$command, $rs] = fixtureCommand(['1701']);
            if ($keepOriginal) {
                $rs->metadata['1701']['status'] = 'pending_keep';
            }
            // A current MD5 field may differ; the archive is checked against upload history.
            $rs->metadata['1701']['md5'] = str_repeat('b', 32);
            $expected = snapshot($command);
            harvestWithGap($command, [record('1701')]);
            check($rs->metadata['1701']['status'] === ($keepOriginal ? 'offloaded_keep' : 'offloaded'), 'A changed current MD5 field must not block a verified upload.');
            check(reconcileCursor($command, $expected), 'Completion and cursor verification must not read original bytes.');
        }
    };

    $tests['invalid preservation checksums still block finalization and cursor advancement'] = function (): void {
        foreach (['', 'not-an-md5', str_repeat('b', 32)] as $checksum) {
            [$command, $rs] = fixtureCommand(['1702']);
            $expected = snapshot($command);
            harvestWithGap($command, [record('1702', 'completed', $checksum)]);
            check($rs->replaced === [] && $rs->metadata['1702']['status'] === 'pending', 'Invalid or unrecognized archive MD5 must preserve the original.');
            check(!reconcileCursor($command, $expected), 'An unverified archive must not satisfy the expected upload.');
        }
    };

    $tests['historical upload checksums remain usable for their resource'] = function (): void {
        [$command, $rs] = fixtureCommand(['1703']);
        $newMd5 = str_repeat('b', 32);
        property($command, 'knownOffloadChecksumsByResource', ['1703' => [ARCHIVED_MD5 => [], $newMd5 => []]]);
        $rs->metadata['1703']['md5'] = $newMd5;
        $expected = snapshot($command);
        harvestWithGap($command, [record('1703')]);
        check($rs->replaced === ['1703'] && reconcileCursor($command, $expected), 'A known historical upload can finalize an unchanged original.');
    };

    $tests['a checksum uploaded for another resource cannot approve this resource'] = function (): void {
        [$command, $rs] = fixtureCommand(['1704']);
        property($command, 'knownOffloadChecksumsByResource', ['1704' => [str_repeat('c', 32) => []], '9999' => [ARCHIVED_MD5 => []]]);
        harvestWithGap($command, [record('1704')]);
        check($rs->replaced === [] && !isset($rs->metadata['1704']['asset_url']), 'Resource ID and uploaded MD5 must match together.');
    };

    $tests['cursor diagnostics explain all unresolved uploads without additional metadata requests'] = function (): void {
        [$command, $rs] = fixtureCommand(['1801', '1802', '1803', '1804', '1805']);
        $expected = snapshot($command);
        $rs->metadata['1801']['status'] = 'offloaded';
        $rs->metadata['1801']['error'] = 'Previous offload failed.';
        harvestWithGap($command, [
            record('1801'), record('1802', 'in_progress'),
            record('1804', 'completed', str_repeat('b', 32)),
            record('1805'), record('1805', 'in_progress'),
        ]);
        $readsBefore = $rs->metadataReads;
        $metadataBefore = $rs->metadata;
        check(!reconcileCursor($command, $expected, $log), 'Unresolved uploads must retain the cursor.');
        check($rs->metadataReads === $readsBefore && $rs->metadata === $metadataBefore,
            'Explaining known blockers must use existing observations without extra reads or writes.');
        preg_match_all('/^WARNING: Cursor blocked for resource (\d+): (.+)$/m', $log, $matches, PREG_SET_ORDER);
        $diagnostics = [];
        foreach ($matches as $match) {
            $diagnostics[$match[1]] = json_decode($match[2], true, 512, JSON_THROW_ON_ERROR);
        }
        check(array_keys($diagnostics) === [1801, 1802, 1803, 1804],
            'The first local blocker must not hide other unresolved uploads; completed historical versions must not be mislabeled.');
        check($diagnostics[1801]['resource_status'] === 'offloaded'
            && $diagnostics[1801]['offload_error'] === 'Previous offload failed.'
            && str_contains($diagnostics[1801]['reason'], 'offload error is not empty'),
            'An apparently completed resource must explain its remaining error.');
        check($diagnostics[1802]['archive_statuses'] === ['in_progress']
            && str_contains($diagnostics[1802]['reason'], 'No completed'), 'In-progress archival must be distinguishable.');
        check(str_contains($diagnostics[1803]['reason'], 'No OAI-PMH record was retrieved'), 'Missing harvest evidence must be distinguishable.');
        check(str_contains($diagnostics[1804]['reason'], 'uploaded MD5 check')
            && $diagnostics[1804]['checksum_error'] !== null, 'A checksum mismatch must not be mislabeled as missing.');
    };

    $tests['silent finalization blockers report empty and unhandled ResourceSpace statuses'] = function (): void {
        foreach (['' => 'status is empty', 'manual_review' => 'not handled by automatic finalization'] as $status => $reason) {
            [$command, $rs] = fixtureCommand(['1806']);
            $rs->metadata['1806']['status'] = $status;
            $expected = snapshot($command);
            check($expected === [], 'This fixture is outside the outstanding-upload selection.');
            harvestWithGap($command, [record('1806')]);
            check(!reconcileCursor($command, $expected, $log), 'Existing finalization restrictions must remain unchanged.');
            check(str_contains($log, 'Cursor blocked for resource 1806:')
                && str_contains($log, $reason) && str_contains($log, '"expected_upload":false'),
                'The log must identify and explain a blocker even outside the initial inventory.');
            check($rs->metadata['1806']['status'] === $status && $rs->replaced === [],
                'Diagnostics must not change the resource status or replace an original.');
        }
    };

    $tests['failed finalization writes retain their concrete reason in the cursor report'] = function (): void {
        [$command, $rs] = fixtureCommand(['1807']);
        $expected = snapshot($command);
        $rs->failedWrites['1807']['status'] = true;
        harvestWithGap($command, [record('1807')]);
        check(!reconcileCursor($command, $expected, $log), 'A failed final status write must still block the cursor.');
        check(str_contains($log, 'Cursor blocked for resource 1807:')
            && str_contains($log, 'final Offloaded status could not be written'),
            'The final diagnostic must retain the actual failure, not just a generic unfinished count.');
    };

    $tests['a resolved blocker leaves no stale diagnostic and permits the existing cursor fallback'] = function (): void {
        [$command, $rs] = fixtureCommand(['1808']);
        $expected = snapshot($command);
        $rs->metadata['1808']['status'] = 'offloaded';
        $rs->metadata['1808']['error'] = 'Previous error.';
        harvestWithGap($command, [record('1808')]);
        check(!reconcileCursor($command, $expected, $log), 'The unresolved error must be reported first.');
        $rs->metadata['1808']['status'] = 'pending';
        harvestWithGap($command, [record('1808')]);
        check(reconcileCursor($command, $expected, $log), 'Successful finalization of every expected upload must still permit advancement.');
        check(!str_contains($log, 'Cursor blocked for resource') && value($command, 'resourcesAwaitingFinalization') === [],
            'Successful processing must remove the old blocker and its diagnostic.');
    };

    foreach ($tests as $name => $test) {
        $test();
        echo 'PASS: ' . $name . PHP_EOL;
    }
    echo count($tests) . ' offline regression scenarios passed.' . PHP_EOL;
}

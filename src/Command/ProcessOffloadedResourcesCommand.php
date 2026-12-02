<?php

namespace App\Command;

use App\Entity\FileChecksum;
use App\ResourceSpace\ResourceSpace;
use App\Util\DateTimeUtil;
use App\Util\OaiPmhApiUtil;
use App\Util\OffloadLock;
use App\Util\RestApi;
use App\Util\XMLUtil;
use DateTime;
use DateTimeZone;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\ORM\EntityManagerInterface;
use Exception;
use Phpoaipmh\Client;
use Phpoaipmh\Endpoint;
use Phpoaipmh\Exception\HttpException;
use Phpoaipmh\Exception\OaipmhException;
use Phpoaipmh\Granularity;
use Phpoaipmh\HttpAdapter\CurlAdapter;
use Phpoaipmh\RecordIteratorInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

class ProcessOffloadedResourcesCommand extends Command
{
    private const OAI_CLOCK_SKEW_SECONDS = 7200;

    private ParameterBagInterface $params;
    private EntityManagerInterface $entityManager;
    private bool $dryRun;
    private bool $verbose;
    private ResourceSpace $resourceSpace;
    private array $offloadStatusField;
    private array $resourceSpaceMetadataFields;
    private bool $deleteOriginals;
    private string $connectorUrl;
    private bool $processError = false;
    private bool $coverageError = false;
    private bool $allExpectedUploadsFinalized = false;
    /** Expected full MD5s per resource, with their delivery time if the database receipt is still open. */
    private array $awaitingConfirmation = [];
    /** A previous confirmation returned this resource to the upload queue. */
    private array $queuedNewOriginals = [];
    private array $collectionEndpoints = [];
    private array $finalizedUploads = [];
    private array $resourcesAwaitingFinalization = [];
    private ?int $resourceIdFilter = null;
    private ?DateTime $fromFilter = null;
    private ?DateTime $untilFilter = null;

    private RestApi $restApi;
    private array $resourcesProcessed;
    private array $resourcesSeen;
    private array $resourceArchiveStatuses;
    private array $observedArchiveStatuses;
    private array $md5VerifiedResourceIds;
    private array $resourceChecksumMismatches;
    private ?array $knownOffloadChecksumsByResource = null;
    private int $pendingProcessingGraceSeconds;

    public function __construct(ParameterBagInterface $params, EntityManagerInterface $entityManager, $dryRun = false)
    {
        $this->params = $params;
        $this->entityManager = $entityManager;
        $this->dryRun = $dryRun;
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('app:process-offloaded-resources')
            ->setDescription('Checks the status of offloaded images and deletes originals if successful.')
            ->addOption('resource-id', null, InputOption::VALUE_REQUIRED, 'Only repair this numeric ResourceSpace resource ID.')
            ->addOption('from', null, InputOption::VALUE_REQUIRED, 'Start of the targeted OAI-PMH window (YYYY-MM-DD).')
            ->addOption('until', null, InputOption::VALUE_REQUIRED, 'End of the targeted OAI-PMH window (YYYY-MM-DD, inclusive).');
    }

    public function setVerbose($verbose): void
    {
        $this->verbose = $verbose;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->configureTargetOptions(
            $input->getOption('resource-id'),
            $input->getOption('from'),
            $input->getOption('until'),
            $output
        )) {
            return Command::INVALID;
        }
        $this->verbose = $input->getOption('verbose');
        return $this->process();
    }

    public function configureTargetOptions($resourceId, $from, $until, OutputInterface $output): bool
    {
        if ($resourceId === null && $from === null && $until === null) {
            return true;
        }
        if (!is_string($resourceId) || !ctype_digit($resourceId) || (int) $resourceId < 1) {
            $output->writeln('<error>--resource-id must be a positive numeric ResourceSpace ID.</error>');
            return false;
        }
        if (!is_string($from) || !is_string($until)) {
            $output->writeln('<error>A targeted process requires both --from and --until in YYYY-MM-DD format.</error>');
            return false;
        }

        $utc = new DateTimeZone('UTC');
        $fromDate = DateTime::createFromFormat('!Y-m-d', $from, $utc);
        $untilDate = DateTime::createFromFormat('!Y-m-d', $until, $utc);
        if ($fromDate === false || $untilDate === false
            || $fromDate->format('Y-m-d') !== $from
            || $untilDate->format('Y-m-d') !== $until) {
            $output->writeln('<error>--from and --until must be valid dates in YYYY-MM-DD format.</error>');
            return false;
        }
        $untilDate->setTime(23, 59, 59);
        if ($fromDate > $untilDate) {
            $output->writeln('<error>--from must not be later than --until.</error>');
            return false;
        }

        $this->resourceIdFilter = (int) $resourceId;
        $this->fromFilter = $fromDate;
        $this->untilFilter = $untilDate;
        return true;
    }

    // Returns a non-zero exit code when OAI-PMH or ResourceSpace calls failed, so cron notices
    public function process(): int
    {
        if ($this->dryRun) {
            return $this->processUploads();
        }
        return OffloadLock::run($this->params->get('output_folder'), $this->processUploads(...));
    }

    private function processUploads(): int
    {
        $this->resourceSpace = new ResourceSpace($this->params);
        $this->restApi = new RestApi($this->params);

        $lastProcessedTimestampFile = $this->params->get('last_processed_timestamp_file');
        $this->deleteOriginals = $this->params->get('delete_originals');
        $this->connectorUrl = $this->params->get('connector_url');
        $this->offloadStatusField = $this->params->get('offload_status_field');
        $this->resourceSpaceMetadataFields = $this->params->get('resourcespace_metadata_fields');
        $collections = $this->params->get('collections');
        $collectionKey = $collections['key'];
        $this->resourcesProcessed = array();
        $this->resourcesSeen = array();
        $this->resourceArchiveStatuses = array();
        $this->observedArchiveStatuses = array();
        $this->md5VerifiedResourceIds = array();
        $this->resourceChecksumMismatches = array();
        $this->knownOffloadChecksumsByResource = null;
        $this->awaitingConfirmation = [];
        $this->queuedNewOriginals = [];
        $this->collectionEndpoints = [];
        $this->allExpectedUploadsFinalized = false;
        $this->finalizedUploads = [];
        $this->resourcesAwaitingFinalization = [];
        $pendingProcessingGraceHours = $this->params->has('pending_processing_grace_hours')
            ? $this->params->get('pending_processing_grace_hours')
            : 720; // 30 days
        if (!is_numeric($pendingProcessingGraceHours) || (int) $pendingProcessingGraceHours < 1) {
            echo 'ERROR: pending_processing_grace_hours must be a positive number.' . PHP_EOL;
            return Command::INVALID;
        }
        $this->pendingProcessingGraceSeconds = (int) $pendingProcessingGraceHours * 3600;

        if ($this->resourceIdFilter !== null) {
            $resourceReadFailed = false;
            $rawResourceData = $this->resourceSpace->getRawResourceFieldData($this->resourceIdFilter, $resourceReadFailed);
            if ($resourceReadFailed || $rawResourceData === null) {
                echo 'ERROR: Could not retrieve ResourceSpace metadata for resource ' . $this->resourceIdFilter . '.' . PHP_EOL;
                return 1;
            }
            $resourceMetadata = $this->resourceSpace->getResourceFieldDataAsAssocArray($rawResourceData);
            if (!$this->loadKnownOffloadChecksums()) {
                return 1;
            }
            $this->rememberLegacyPendingVersion($this->resourceIdFilter, $resourceMetadata);
            $collection = $resourceMetadata[$collectionKey] ?? '';
            if (!in_array($collection, $collections['values'], true)) {
                echo 'ERROR: Resource ' . $this->resourceIdFilter . ' has no configured collection.' . PHP_EOL;
                return 1;
            }

            $this->verboseLog('Searching OAI-PMH collection ' . $collection . ' for ResourceSpace resource '
                . $this->resourceIdFilter . ' from ' . $this->fromFilter->format(DATE_ATOM)
                . ' until ' . $this->untilFilter->format(DATE_ATOM) . '.');
            $this->processOaiPmhApi([$collection], $this->fromFilter, $this->untilFilter);
            $this->reportTargetedResourceStatus($this->resourceIdFilter);
            if (!in_array((string) $this->resourceIdFilter, $this->resourcesProcessed, true)) {
                echo 'ERROR: No completed meemoo record for ResourceSpace resource ' . $this->resourceIdFilter
                    . ' was found in the selected OAI-PMH window.' . PHP_EOL;
                $this->processError = true;
            }
        } else {
            $lastOffloadTimestampFile = $this->params->get('last_offload_timestamp_file');
            if (file_exists($lastOffloadTimestampFile)) {
                $file = fopen($lastOffloadTimestampFile, "r") or die("ERROR: Unable to open file containing last offload timestamp ('" . $lastOffloadTimestampFile . "').");
                $lastOffloadTimestamp = intval(fgets($file));
                fclose($file);
            } else {
                die("ERROR: Unable to locate file containing last offload timestamp ('" . $lastOffloadTimestampFile . "').");
            }

            // Also grab the last processed timestamp in case the OAI-PMH API was having issues
            if (file_exists($lastProcessedTimestampFile)) {
                $file = fopen($lastProcessedTimestampFile, "r") or die("ERROR: Unable to open file containing last processed timestamp ('" . $lastProcessedTimestampFile . "').");
                $lastProcessedTimestamp = intval(fgets($file));
                fclose($file);
            } else {
                die("ERROR: Unable to locate file containing last processed timestamp ('" . $lastProcessedTimestampFile . "').");
            }

            // Keep the cursor safety behavior after incomplete runs, but always revisit at least
            // the complete pending grace period. The extra two hours compensate for possible UTC
            // differences in meemoo's OAI-PMH datestamps.
            $cursorTimestamp = min($lastOffloadTimestamp, $lastProcessedTimestamp) - self::OAI_CLOCK_SKEW_SECONDS;
            $rollingLookbackTimestamp = time()
                - $this->pendingProcessingGraceSeconds
                - self::OAI_CLOCK_SKEW_SECONDS;
            $oaiFromTimestamp = min($cursorTimestamp, $rollingLookbackTimestamp);

            $oaiFromDateTime = new DateTime(DateTimeUtil::formatTimestampWithTimezone($oaiFromTimestamp));
            // Bound both the harvest and its cursor before taking the upload snapshot.
            // Changes during a long run must remain inside the next run's coverage.
            $oaiUntilDateTime = new DateTime('now', new DateTimeZone('UTC'));
            $expectedUploads = $this->snapshotOutstandingUploads($collections['values'], $collectionKey);
            $this->verboseLog('Processing OAI-PMH records since ' . $oaiFromDateTime->format(DATE_ATOM) . '.');
            $this->processOaiPmhApi($collections['values'], $oaiFromDateTime, $oaiUntilDateTime);
            // Even a partial harvest can report the age of an outstanding delivery.
            // The age alone never establishes a failed transfer.
            $this->processMissingResources($collections['values'], $collectionKey);
            if ($this->coverageError) {
                $this->allExpectedUploadsFinalized = $this->verifyAllExpectedUploadsFinalized(
                    $expectedUploads, $collections['values'], $collectionKey
                );
            }

            if ($this->shouldAdvanceLastProcessedTimestamp()) {
                $timestamp = $oaiUntilDateTime->getTimestamp();
                $file = fopen($lastProcessedTimestampFile, "w") or die("Unable to open file containing last processed timestamp ('" . $lastProcessedTimestampFile . "').");
                fwrite($file, $timestamp);
                fclose($file);
                if ($this->coverageError) {
                    echo 'WARNING: The processing cursor was advanced to ' . $oaiUntilDateTime->format(DATE_ATOM)
                        . ' despite the OAI-PMH error: all ' . count($expectedUploads)
                        . ' outstanding uploads were fully verified in ResourceSpace. The API error remains logged.' . PHP_EOL;
                }
            } elseif ($this->coverageError) {
                echo 'WARNING: The processing cursor was not advanced because OAI-PMH coverage is incomplete; '
                    . 'successfully retrieved records were still processed and the missing periods will be retried.' . PHP_EOL;
            }
        }

        return $this->processError ? 1 : 0;
    }

    private function shouldAdvanceLastProcessedTimestamp(): bool
    {
        return !$this->dryRun
            && (!$this->coverageError || $this->allExpectedUploadsFinalized)
            && $this->resourceIdFilter === null;
    }

    /**
     * Snapshot unfinished uploads before processing changes their status. Ready/failed
     * resources with neither a stored checksum nor an offload time were never uploaded
     * and belong to the later upload phase (including rejected formats/metadata).
     */
    private function snapshotOutstandingUploads(array $collections, string $collectionKey): ?array
    {
        if (!$this->loadKnownOffloadChecksums()) {
            return null;
        }
        $values = $this->offloadStatusField['values'];
        $statusKey = $this->offloadStatusField['key'];
        $pendingStatuses = [$values['offload_pending'], $values['offload_pending_but_keep_original']];
        $filters = array_unique(array_merge($pendingStatuses, [
            $values['offload'], $values['offload_but_keep_original'],
            $values['offload_failed'], $values['offload_failed_but_keep_original'],
            $values['offloaded_now_delete_original'],
        ]));
        $snapshot = [];
        $seenIds = [];
        try {
            foreach ($collections as $collection) {
                foreach ($filters as $status) {
                    $search = urlencode('"' . $collectionKey . ':' . $collection . '" "' . $statusKey . ':' . $status . '"');
                    $offset = 0;
                    $total = null;
                    do {
                        $page = $this->resourceSpace->getResourcesChunk($search, $offset, 500);
                        if (!is_array($page) || !isset($page['total'], $page['data'])
                            || !ctype_digit((string) $page['total']) || !is_array($page['data'])
                            || !array_is_list($page['data']) || count($page['data']) > 500
                            || ($total !== null && $total !== (int) $page['total'])) {
                            throw new \RuntimeException('Incomplete or changing ResourceSpace search for ' . $collection . ' / ' . $status . '.');
                        }
                        $total = (int) $page['total'];
                        $rows = $page['data'];
                        if (($rows === [] && $offset < $total) || $offset + count($rows) > $total) {
                            throw new \RuntimeException('ResourceSpace search count does not match its rows.');
                        }
                        foreach ($rows as $row) {
                            $id = is_array($row) ? (string) ($row['ref'] ?? '') : '';
                            if (!ctype_digit($id) || (int) $id < 1 || isset($seenIds[$id])) {
                                throw new \RuntimeException('ResourceSpace returned an invalid or repeated resource ID.');
                            }
                            $seenIds[$id] = true;
                            $readFailed = false;
                            $raw = $this->resourceSpace->getRawResourceFieldData($id, $readFailed);
                            if ($readFailed || !is_array($raw) || $raw === []) {
                                throw new \RuntimeException('Could not read outstanding resource ' . $id . '.');
                            }
                            $metadata = $this->resourceSpace->getResourceFieldDataAsAssocArray($raw);
                            if (($metadata[$collectionKey] ?? '') !== $collection || ($metadata[$statusKey] ?? '') !== $status) {
                                throw new \RuntimeException('Resource ' . $id . ' changed during the outstanding-upload search.');
                            }
                            $this->rememberLegacyPendingVersion((int) $id, $metadata);
                            $offloadTime = trim((string) ($metadata[$this->resourceSpaceMetadataFields['offload_timestamp_resource']] ?? ''));
                            if (!in_array($status, $pendingStatuses, true)
                                && empty($this->knownOffloadChecksumsByResource[$id]) && $offloadTime === '') {
                                continue;
                            }
                            $keepOriginal = in_array($status, [
                                $values['offload_but_keep_original'], $values['offload_pending_but_keep_original'],
                                $values['offload_failed_but_keep_original'],
                            ], true);
                            $snapshot[$id] = [
                                'collection' => $collection,
                                'filename' => $metadata['originalfilename'] ?? '',
                                'offload_time' => $offloadTime,
                                'final_status' => $values[$keepOriginal ? 'offloaded_but_keep_original' : 'offloaded'],
                            ];
                        }
                        $offset += count($rows);
                    } while ($offset < $total);
                }
            }
        } catch (\Throwable $e) {
            echo 'WARNING: Cannot prove all outstanding uploads are accounted for: ' . $e->getMessage()
                . ' Cursor advancement will require complete OAI-PMH coverage.' . PHP_EOL;
            return null;
        }
        $this->verboseLog('Found ' . count($snapshot) . ' outstanding uploads in a complete ResourceSpace search.');
        return $snapshot;
    }

    private function verifyAllExpectedUploadsFinalized(?array $expected, array $collections, string $collectionKey): bool
    {
        if ($this->dryRun || $this->resourceIdFilter !== null || $expected === null) {
            return false;
        }
        $blocked = false;
        if ($this->resourcesAwaitingFinalization !== []) {
            echo 'WARNING: Cannot advance the processing cursor: ' . count($this->resourcesAwaitingFinalization)
                . ' retrieved resources did not complete local finalization.' . PHP_EOL;
            foreach ($this->resourcesAwaitingFinalization as $id => $diagnostic) {
                $this->logCursorBlocker($id, $diagnostic + ['expected_upload' => isset($expected[$id])]);
            }
            $blocked = true;
        }
        // Report every unresolved expected upload using the harvested data, even when
        // another record already blocks advancement. This adds no API requests.
        foreach ($expected as $id => $upload) {
            $evidence = $this->finalizedUploads[$id] ?? null;
            if ($evidence === null) {
                $blocked = true;
                if (isset($this->resourcesAwaitingFinalization[$id])) {
                    continue; // Already explained above, including its ResourceSpace state.
                }
                $statuses = array_keys($this->observedArchiveStatuses[$id] ?? []);
                if ($statuses === []) {
                    $reason = 'No OAI-PMH record was retrieved for this expected upload.';
                } elseif (empty($this->md5VerifiedResourceIds[$id])) {
                    $reason = 'No retrieved archive record passed the resource ID and uploaded MD5 check.';
                } elseif (in_array((string) $id, $this->resourcesProcessed, true)) {
                    $reason = 'A completed archive record was found, but this run did not finalize the expected upload.';
                } else {
                    $reason = 'No completed, MD5-verified archive record finalized this expected upload.';
                }
                $this->logCursorBlocker($id, [
                    'reason' => $reason, 'collection' => $upload['collection'], 'expected_upload' => true,
                    'archive_statuses' => $statuses,
                    'checksum_error' => $this->resourceChecksumMismatches[$id] ?? null,
                ]);
                continue;
            }
            if ($upload['filename'] === '' || $upload['offload_time'] === ''
                || $evidence['collection'] !== $upload['collection']
                || $evidence['source_filename'] !== $upload['filename']
                || $evidence['offload_time'] !== $upload['offload_time']) {
                $this->logCursorBlocker($id, [
                    'reason' => 'Finalization does not match the expected collection, filename or offload time.',
                    'expected' => $upload,
                    'observed' => array_intersect_key($evidence, array_flip(['collection', 'source_filename', 'offload_time'])),
                ]);
                $blocked = true;
            }
        }
        if ($blocked) {
            return false;
        }
        foreach ($expected as $id => $upload) {
            $evidence = $this->finalizedUploads[$id];
            $readFailed = false;
            $raw = $this->resourceSpace->getRawResourceFieldData($id, $readFailed);
            if ($readFailed || !is_array($raw) || $raw === []) {
                echo 'WARNING: Cannot verify final ResourceSpace state for upload ' . $id . '.' . PHP_EOL;
                return false;
            }
            $metadata = $this->resourceSpace->getResourceFieldDataAsAssocArray($raw);
            if (($metadata[$this->offloadStatusField['key']] ?? '') !== $upload['final_status']
                || ($metadata[$collectionKey] ?? '') !== $upload['collection']
                || trim((string) ($metadata[$this->resourceSpaceMetadataFields['offload_timestamp_resource']] ?? '')) !== $upload['offload_time']
                || trim((string) ($metadata[$this->resourceSpaceMetadataFields['offload_error']] ?? '')) !== ''
                || !$this->containsUrl((string) ($metadata[$this->resourceSpaceMetadataFields['meemoo_asset_url']] ?? ''), $evidence['asset_url'])
                || !$this->containsUrl((string) ($metadata[$this->resourceSpaceMetadataFields['meemoo_image_url']] ?? ''), $evidence['image_url'])) {
                echo 'WARNING: Final ResourceSpace state for upload ' . $id . ' is incomplete or changed; cursor retained.' . PHP_EOL;
                return false;
            }
            $filename = (string) ($metadata['originalfilename'] ?? '');
            $replaced = $this->deleteOriginals
                && $upload['final_status'] === $this->offloadStatusField['values']['offloaded'];
            if ($replaced) {
                // Record actual replacement success, after the upload ID+MD5 check.
                if (!$evidence['replacement_completed'] || !$this->resourceSpace->isReplacementFilename($id, $filename)) {
                    echo 'WARNING: Cannot verify replacement completion for upload ' . $id . '; cursor retained.' . PHP_EOL;
                    return false;
                }
            } else {
                // The original was checked before finalization. Here we re-read the final metadata.
                if ($filename !== $upload['filename']) {
                    echo 'WARNING: Filename changed for finalized upload ' . $id . '; cursor retained.' . PHP_EOL;
                    return false;
                }
            }
        }
        // Catch new uploads or status changes during the run; an empty list alone
        // would not prove that the original snapshot was successfully finalized.
        $remaining = $this->snapshotOutstandingUploads($collections, $collectionKey);
        if ($remaining === null || $remaining !== []) {
            echo 'WARNING: Outstanding uploads remain or could not be checked completely; processing cursor retained.' . PHP_EOL;
            return false;
        }
        echo 'INFO: All ' . count($expected) . ' expected uploads are fully finalized; no outstanding uploads remain.' . PHP_EOL;
        return true;
    }

    private function logCursorBlocker($resourceId, array $diagnostic): void
    {
        echo 'WARNING: Cursor blocked for resource ' . $resourceId . ': '
            . json_encode($diagnostic, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)
            . PHP_EOL;
    }

    private function processOaiPmhApi($collections, DateTime $from, ?DateTime $until = null): void
    {
        $overrideCertificateAuthorityFile = $this->params->get('override_certificate_authority');
        $sslCertificateAuthorityFile = $this->params->get('ssl_certificate_authority_file');
        $oaiPmhApi = $this->params->get('oai_pmh_api');
        $archiveMd5Xpath = $oaiPmhApi['archive_md5_xpath'] ?? XMLUtil::PRESERVATION_MD5_XPATH;
        if (!is_string($archiveMd5Xpath) || trim($archiveMd5Xpath) === '') {
            echo 'ERROR: oai_pmh_api.archive_md5_xpath must be a non-empty XPath.' . PHP_EOL;
            $this->processError = true;
            $this->coverageError = true;
            return;
        }

        $harvestWindows = $this->createDailyHarvestWindows($from, $until);
        if ($harvestWindows === []) {
            echo 'ERROR: The OAI-PMH harvest start is later than its end.' . PHP_EOL;
            $this->processError = true;
            $this->coverageError = true;
            return;
        }

        foreach($collections as $collection) {
            $harvestedRecords = [];
            $collectionHarvestComplete = true;

            try {
                $this->verboseLog('Starting OAI-PMH collection ' . $collection . '.');
                $oaiGranularity = null;
                $oaiPmhEndpoint = OaiPmhApiUtil::connect(
                    $this->restApi,
                    $oaiPmhApi,
                    $collection,
                    $overrideCertificateAuthorityFile,
                    $sslCertificateAuthorityFile,
                    $oaiGranularity
                );
                if ($oaiPmhEndpoint === null) {
                    throw new Exception('Could not connect to the OAI-PMH endpoint.');
                }
                $this->collectionEndpoints[$collection] = $oaiPmhEndpoint;
            }
            catch(\Throwable $e) {
                echo 'OAI-PMH error (3) at collection ' . $collection . ': ' . $e . PHP_EOL;
                $this->processError = true;
                $this->coverageError = true;
                continue;
            }

            foreach ($harvestWindows as [$windowFrom, $windowUntil]) {
                $windowResult = $this->harvestOaiPmhWindow(
                    $oaiPmhEndpoint,
                    $collection,
                    $windowFrom,
                    $windowUntil,
                    $oaiPmhApi,
                    $archiveMd5Xpath,
                    $oaiGranularity
                );
                if (!$windowResult['complete']) {
                    $collectionHarvestComplete = false;
                }
                // Keep records from partial responses as well as later healthy windows.
                // Keys include the complete extracted record, so retries are deduplicated
                // without hiding another asset, checksum or archive status for the same ID.
                $harvestedRecords += $windowResult['records'];
            }

            if (!$collectionHarvestComplete) {
                echo 'WARNING: OAI-PMH harvest for ' . $collection . ' is incomplete; continuing with '
                    . count($harvestedRecords) . ' distinct retrieved resource records using the normal ID/MD5 checks.' . PHP_EOL;
            } else {
                $this->verboseLog('Finished OAI-PMH harvest for ' . $collection . ' (' . count($harvestedRecords)
                    . ' distinct resource records across ' . count($harvestWindows) . ' daily windows).');
            }

            if (!$this->loadKnownOffloadChecksums()) {
                return;
            }

            foreach ($harvestedRecords as $harvestedRecord) {
                $this->processHarvestedRecord($harvestedRecord, $oaiPmhApi['completed_status']);

                // A targeted repair needs only the first completed, ID+MD5-verified record.
                if ($this->resourceIdFilter !== null
                    && in_array((string) $this->resourceIdFilter, $this->resourcesProcessed, true)) {
                    break;
                }
            }
        }
    }

    private function createDailyHarvestWindows(DateTime $from, ?DateTime $until): array
    {
        $utc = new DateTimeZone('UTC');
        $windowStart = (clone $from)->setTimezone($utc);
        $harvestUntil = $until === null
            ? new DateTime('now', $utc)
            : (clone $until)->setTimezone($utc);
        $windows = [];

        while ($windowStart <= $harvestUntil) {
            $windowEnd = (clone $windowStart)->setTime(23, 59, 59);
            if ($windowEnd > $harvestUntil) {
                $windowEnd = clone $harvestUntil;
            }

            $windows[] = [clone $windowStart, $windowEnd];
            $windowStart = (clone $windowEnd)->modify('+1 second');
        }

        return $windows;
    }

    /** @return array{records: array<string, array>, complete: bool} */
    private function harvestOaiPmhWindow(
        Endpoint $oaiPmhEndpoint,
        string $collection,
        DateTime $from,
        DateTime $until,
        array $oaiPmhApi,
        string $archiveMd5Xpath,
        string $oaiGranularity
    ): array {
        $recordCount = 0;
        $records = null;
        $harvestedRecords = [];
        $harvestComplete = false;
        $invalidRecordCount = 0;
        $windowLabel = $from->format('Y-m-d\TH:i:s\Z') . ' until ' . $until->format('Y-m-d\TH:i:s\Z');

        try {
            $this->verboseLog('Requesting OAI-PMH records for ' . $collection . ' from ' . $windowLabel . '.');
            $records = $oaiPmhEndpoint->listRecords($oaiPmhApi['metadata_prefix'], $from, $until);

            foreach($records as $record) {
                $recordCount++;
                if($recordCount === 1 || $recordCount % 100 === 0) {
                    $this->verboseLog('Harvesting OAI-PMH record ' . $recordCount . ' for ' . $collection
                        . ' in window ' . $windowLabel . '.');
                }

                try {
                    if (!isset($record->metadata)) {
                        // Deleted OAI-PMH records legitimately have a header without metadata and
                        // cannot be linked to ResourceSpace.
                        if (isset($record->header['status']) && (string) $record->header['status'] === 'deleted') {
                            continue;
                        }
                        throw new \UnexpectedValueException(
                            'OAI-PMH record ' . $recordCount . ' for ' . $collection . ' has no metadata.'
                        );
                    }
                    if (!isset($record->header->identifier) || trim((string) $record->header->identifier) === '') {
                        throw new \UnexpectedValueException(
                            'OAI-PMH record ' . $recordCount . ' for ' . $collection . ' has no identifier.'
                        );
                    }

                    $metadata = $record->metadata->children($oaiPmhApi['namespace'], true);
                    foreach ($this->extractHarvestedRecords(
                        $collection,
                        (string) $record->header->identifier,
                        $metadata,
                        $oaiPmhApi['resource_data_xpath'] . '/' . $oaiPmhApi['resourcespace_id'],
                        $oaiPmhApi['media_id_xpath'],
                        $oaiPmhApi['archive_status_xpath'],
                        $archiveMd5Xpath
                    ) as $harvestedRecord) {
                        $harvestedRecords[] = $harvestedRecord;
                    }
                } catch (\Throwable $e) {
                    echo 'ERROR: Invalid OAI-PMH record ' . $recordCount . ' for ' . $collection
                        . ' in window ' . $windowLabel . ': ' . $e->getMessage()
                        . ' Continuing with the remaining records.' . PHP_EOL;
                    $invalidRecordCount++;
                    $this->processError = true;
                }
            }

            $harvestComplete = $this->validateCompletedHarvest($collection, $records, $recordCount)
                && $invalidRecordCount === 0;
        }
        catch(OaipmhException $e) {
            if($e->getOaiErrorCode() == 'noRecordsMatch' && $recordCount === 0) {
                $harvestComplete = true;
            } elseif ($recordCount > 0 && in_array($e->getOaiErrorCode(), ['noRecordsMatch', 'badResumptionToken'], true)) {
                return $this->retryHarvestAsSmallerWindows(
                    $oaiPmhEndpoint,
                    $collection,
                    $from,
                    $until,
                    $oaiPmhApi,
                    $archiveMd5Xpath,
                    $oaiGranularity,
                    $recordCount,
                    $records,
                    $harvestedRecords
                );
            } else {
                echo 'OAI-PMH error (1) at collection ' . $collection . ' for window '
                    . $windowLabel . ': ' . $e . PHP_EOL;
                $this->processError = true;
                $this->coverageError = true;
            }
        }
        catch(HttpException $e) {
            if($this->isNoRecordsHttpException($e)) {
                return $this->retryHarvestAsSmallerWindows(
                    $oaiPmhEndpoint,
                    $collection,
                    $from,
                    $until,
                    $oaiPmhApi,
                    $archiveMd5Xpath,
                    $oaiGranularity,
                    $recordCount,
                    $records,
                    $harvestedRecords
                );
            } else {
                echo 'OAI-PMH error (2) at collection ' . $collection . ' for window '
                    . $windowLabel . ': ' . $e . PHP_EOL;
                $this->processError = true;
                $this->coverageError = true;
            }
        }
        catch(\Throwable $e) {
            echo 'OAI-PMH error (3) at collection ' . $collection . ' for window '
                . $windowLabel . ': ' . $e . PHP_EOL;
            $this->processError = true;
            $this->coverageError = true;
        }

        if (!$harvestComplete) {
            $this->processError = true;
            $this->coverageError = true;
            echo 'WARNING: Incomplete OAI-PMH window for ' . $collection . ' (' . $windowLabel . '); retaining '
                . count($harvestedRecords) . ' retrieved resource records and continuing with later windows.' . PHP_EOL;
        } else {
            $this->verboseLog('Finished OAI-PMH window for ' . $collection . ' (' . $recordCount
                . ' records, ' . $windowLabel . ').');
        }

        return $this->createHarvestResult($harvestedRecords, $harvestComplete);
    }

    /** @return array{records: array<string, array>, complete: bool} */
    private function createHarvestResult(array $records, bool $complete): array
    {
        $uniqueRecords = [];
        foreach ($records as $record) {
            $uniqueRecords[hash('sha256', serialize($record))] = $record;
        }
        return [
            'records' => $uniqueRecords,
            'complete' => $complete,
        ];
    }

    private function retryHarvestAsSmallerWindows(
        Endpoint $oaiPmhEndpoint,
        string $collection,
        DateTime $from,
        DateTime $until,
        array $oaiPmhApi,
        string $archiveMd5Xpath,
        string $oaiGranularity,
        int $partialRecordCount,
        ?RecordIteratorInterface $records,
        array $partialHarvestedRecords
    ): array {
        if ($oaiGranularity !== Granularity::DATE_AND_TIME || $from >= $until) {
            echo 'ERROR: OAI-PMH could not complete window ' . $from->format('Y-m-d\TH:i:s\Z')
                . ' until ' . $until->format('Y-m-d\TH:i:s\Z') . ' for ' . $collection
                . ' and the window cannot be split any further.' . PHP_EOL;
            $this->processError = true;
            $this->coverageError = true;
            return $this->createHarvestResult($partialHarvestedRecords, false);
        }

        // getTotalRecordCount() lazily starts the first request when no record was retrieved.
        // After an initial 404 that would repeat the same failing request outside our catch block.
        $expectedRecordCount = $partialRecordCount === 0 || $records === null
            ? null
            : $records->getTotalRecordCount();
        $progressLabel = $expectedRecordCount === null
            ? $partialRecordCount . ' records (advertised total unknown)'
            : $partialRecordCount . ' of ' . (int) $expectedRecordCount . ' advertised records';
        $middleTimestamp = intdiv($from->getTimestamp() + $until->getTimestamp(), 2);
        $utc = new DateTimeZone('UTC');
        $leftUntil = (new DateTime('@' . $middleTimestamp))->setTimezone($utc);
        $rightFrom = (new DateTime('@' . ($middleTimestamp + 1)))->setTimezone($utc);

        $this->verboseLog('OAI-PMH stopped after ' . $progressLabel . ' for ' . $collection
            . '; retrying the window as two smaller windows.');

        $leftResult = $this->harvestOaiPmhWindow(
            $oaiPmhEndpoint,
            $collection,
            $from,
            $leftUntil,
            $oaiPmhApi,
            $archiveMd5Xpath,
            $oaiGranularity
        );
        // A failed left half must not prevent checking the independent right half.
        $rightResult = $this->harvestOaiPmhWindow(
            $oaiPmhEndpoint,
            $collection,
            $rightFrom,
            $until,
            $oaiPmhApi,
            $archiveMd5Xpath,
            $oaiGranularity
        );
        $partialResult = $this->createHarvestResult($partialHarvestedRecords, false);
        return [
            'records' => $partialResult['records'] + $leftResult['records'] + $rightResult['records'],
            'complete' => $leftResult['complete'] && $rightResult['complete'],
        ];
    }

    private function validateCompletedHarvest(
        string $collection,
        RecordIteratorInterface $records,
        int $recordCount
    ): bool {
        $expectedRecordCount = $records->getTotalRecordCount();
        if ($expectedRecordCount !== null && (int) $expectedRecordCount !== $recordCount) {
            echo 'ERROR: Incomplete OAI-PMH harvest for ' . $collection . ': received ' . $recordCount
                . ' of ' . (int) $expectedRecordCount . ' advertised records.' . PHP_EOL;
            $this->processError = true;
            $this->coverageError = true;
            return false;
        }

        $resumptionToken = trim((string) ($records->getResumptionToken() ?? ''));
        if ($resumptionToken !== '') {
            echo 'ERROR: Incomplete OAI-PMH harvest for ' . $collection
                . ': a resumption token remained after iteration stopped.' . PHP_EOL;
            $this->processError = true;
            $this->coverageError = true;
            return false;
        }

        if ((int) $records->getNumRetrieved() !== $recordCount) {
            echo 'ERROR: Incomplete OAI-PMH harvest for ' . $collection . ': iterator count '
                . (int) $records->getNumRetrieved() . ' differs from processed count ' . $recordCount . '.' . PHP_EOL;
            $this->processError = true;
            $this->coverageError = true;
            return false;
        }

        return true;
    }

    private function verboseLog($message): void
    {
        if(!$this->verbose) {
            return;
        }

        echo DateTimeUtil::formatTimestampSimple() . ' - ' . $message . PHP_EOL;
        flush();
    }

    private function isNoRecordsHttpException(HttpException $e): bool
    {
        return (int) $e->getCode() === 404 && trim($e->getBody()) === '';
    }

    private function extractHarvestedRecords(
        string $collection,
        string $assetId,
        $record,
        string $resourceIdXpath,
        string $mediaIdXpath,
        string $archiveStatusXpath,
        string $archiveMd5Xpath
    ): array {
        $archiveStatus = null;
        $archiveStatuses = $record->xpath($archiveStatusXpath);
        if (is_array($archiveStatuses)) {
            foreach ($archiveStatuses as $status) {
                $archiveStatus = trim((string) $status);
            }
        }

        $mediaId = null;
        $mediaIds = $record->xpath($mediaIdXpath);
        if (is_array($mediaIds)) {
            foreach ($mediaIds as $candidateMediaId) {
                $mediaId = trim((string) $candidateMediaId);
            }
        }

        $archivedMd5 = XMLUtil::preservationMd5($record, $archiveMd5Xpath);
        $resourceIds = $record->xpath($resourceIdXpath);
        if (!is_array($resourceIds)) {
            return [];
        }

        $harvestedRecords = [];
        foreach ($resourceIds as $id) {
            $resourceId = trim((string) $id);
            if (preg_match('/^[0-9]+$/', $resourceId) !== 1) {
                continue;
            }
            if ($this->resourceIdFilter !== null && (int) $resourceId !== $this->resourceIdFilter) {
                continue;
            }

            $harvestedRecords[] = [
                'collection' => $collection,
                'asset_id' => $assetId,
                'resource_id' => $resourceId,
                'media_id' => $mediaId,
                'archive_status' => $archiveStatus,
                'archive_md5' => $archivedMd5,
            ];
        }

        return $harvestedRecords;
    }

    private function loadKnownOffloadChecksums(): bool
    {
        if ($this->knownOffloadChecksumsByResource !== null) {
            return true;
        }

        try {
            $this->knownOffloadChecksumsByResource = [];
            $rows = $this->entityManager->getConnection()->iterateAssociative(
                'SELECT resource_id, file_checksum, file_state, uploaded_at, source_file_modified, tiff_image_md5_v1
                 FROM file_checksums WHERE file_state IS NULL OR file_state <> ?', [FileChecksum::REPLACEMENT]
            );
            foreach ($rows as $receipt) {
                $resourceId = (string) $receipt['resource_id'];
                $checksum = strtolower(trim($receipt['file_checksum']));
                if (preg_match('/^[0-9a-f]{32}$/', $checksum) === 1) {
                    $this->knownOffloadChecksumsByResource[$resourceId][$checksum] = $receipt;
                    if (in_array($receipt['file_state'], [FileChecksum::PENDING, FileChecksum::VERIFY_PENDING], true)) {
                        $this->awaitingConfirmation[$resourceId][$checksum] = $receipt['uploaded_at'] === null ? false : (int) $receipt['uploaded_at'];
                    }
                    if ($receipt['file_state'] === FileChecksum::NEW_ORIGINAL) {
                        $this->queuedNewOriginals[$resourceId] = true;
                    }
                }
            }
        } catch (\Throwable $e) {
            echo 'ERROR: Could not load the checksums of files uploaded by this connector: '
                . $e->getMessage() . PHP_EOL;
            $this->processError = true;
            $this->coverageError = true;
            $this->knownOffloadChecksumsByResource = null;
            return false;
        }

        return true;
    }

    private function rememberLegacyPendingVersion(int $id, array $metadata): void
    {
        if (!empty($this->awaitingConfirmation[$id]) || isset($this->queuedNewOriginals[$id])) {
            return;
        }
        $values = $this->offloadStatusField['values'];
        $md5 = strtolower(trim((string) ($metadata['md5checksum'] ?? '')));
        $status = $metadata[$this->offloadStatusField['key']] ?? '';
        $recoverDelivery = in_array($status, [$values['offload_failed'], $values['offload_failed_but_keep_original']], true)
            && $this->resourceSpace->isUnresolvedDeliveryError($id, $metadata[$this->resourceSpaceMetadataFields['offload_error']] ?? '');
        if (isset($this->knownOffloadChecksumsByResource[$id][$md5])
            && ($recoverDelivery || in_array($status, [$values['offload_pending'], $values['offload_pending_but_keep_original']], true))) {
            $this->awaitingConfirmation[$id][$md5] = false;
        }
    }

    private function processHarvestedRecord(array $harvestedRecord, array $completedStatuses): void
    {
        $collection = $harvestedRecord['collection'];
        $assetId = $harvestedRecord['asset_id'];
        $resourceId = $harvestedRecord['resource_id'];
        $mediaId = $harvestedRecord['media_id'];
        $archiveStatus = $harvestedRecord['archive_status'];
        $archivedMd5 = $harvestedRecord['archive_md5'];

        $statusLabel = $archiveStatus === null || $archiveStatus === '' ? 'unknown' : $archiveStatus;
        $this->observedArchiveStatuses[$resourceId][$statusLabel] = true;

        $knownChecksums = $this->knownOffloadChecksumsByResource[$resourceId] ?? [];
        if ($archivedMd5 === null || !isset($knownChecksums[$archivedMd5])) {
            // A numeric external identifier may coincidentally equal a ResourceSpace ID. Only
            // report it as a connector mismatch when this resource is known to our checksum DB,
            // or when it was explicitly requested by a targeted command.
            if ($knownChecksums !== [] || $this->resourceIdFilter !== null) {
                $message = $archivedMd5 === null
                    ? 'The OAI-PMH record contains ResourceSpace ID ' . $resourceId
                        . ' but does not contain one valid preservation MD5 checksum.'
                    : 'The OAI-PMH record contains ResourceSpace ID ' . $resourceId
                        . ' but preservation MD5 ' . $archivedMd5
                        . ' does not match a checksum uploaded for that resource by this connector.';
                $this->resourceChecksumMismatches[$resourceId] = $message;
                echo 'WARNING: ' . $message . ' The record was not linked to ResourceSpace.' . PHP_EOL;
            }
            return;
        }
        if (!empty($this->awaitingConfirmation[$resourceId]) && !isset($this->awaitingConfirmation[$resourceId][$archivedMd5])) {
            $this->verboseLog('Resource ' . $resourceId . ' is awaiting a newer delivery; skipping this older archive version.');
            return;
        }
        if (isset($this->queuedNewOriginals[$resourceId]) && empty($this->awaitingConfirmation[$resourceId])) {
            // The new original has no delivery yet. Replayed records all belong to older uploads.
            return;
        }
        $this->md5VerifiedResourceIds[$resourceId] = true;

                if (!in_array($resourceId, $this->resourcesSeen, true)) {
                    $this->resourcesSeen[] = $resourceId;
                }
                $this->resourceArchiveStatuses[$resourceId] = $archiveStatus;

                if($archiveStatus === null || !in_array($archiveStatus, $completedStatuses)) {
                    echo 'Resource ' . $resourceId . ' is still being processed by meemoo (archive status: '
                        . ($archiveStatus === null || $archiveStatus === '' ? 'unknown' : $archiveStatus)
                        . ').' . PHP_EOL;
                } else {
                    // This resource is present in a completed meemoo record even if one of the
                    // local finalization steps below fails. Do not later mislabel it as missing
                    // and overwrite the specific safety error with a generic one.
                    if (!in_array($resourceId, $this->resourcesProcessed, true)) {
                        $this->resourcesProcessed[] = $resourceId;
                    }
                    $this->resourcesAwaitingFinalization[$resourceId] = [
                        'reason' => 'Completed archive record did not finish local finalization.',
                        'collection' => $collection, 'asset_id' => $assetId,
                    ];

                    $imageUrl = empty($mediaId)
                        ? null
                        : $this->connectorUrl . 'download/' . $collection . '/' . $mediaId;
                    $assetUrl = $this->connectorUrl . 'data/' . $collection . '/' . $assetId;

                    $resourceReadFailed = false;
                    $rawResourceData = $this->resourceSpace->getRawResourceFieldData($resourceId, $resourceReadFailed);
                    $resourceMetadata = !$resourceReadFailed && is_array($rawResourceData)
                        ? $this->resourceSpace->getResourceFieldDataAsAssocArray($rawResourceData) : [];
                    if (!$resourceReadFailed && $rawResourceData !== null) {
                        $this->resourcesAwaitingFinalization[$resourceId]['resource_status'] = $resourceMetadata[$this->offloadStatusField['key']] ?? null;
                        $this->resourcesAwaitingFinalization[$resourceId]['offload_error'] = $resourceMetadata[$this->resourceSpaceMetadataFields['offload_error']] ?? '';
                    }
                    if ($resourceReadFailed) {
                        $this->resourcesAwaitingFinalization[$resourceId]['reason'] = 'Could not retrieve ResourceSpace metadata.';
                        echo 'ERROR: Could not retrieve ResourceSpace metadata for resource ' . $resourceId . '.' . PHP_EOL;
                        $this->processError = true;
                    } else if ($rawResourceData == null) {
                        $this->resourcesAwaitingFinalization[$resourceId]['reason'] = 'Resource was not found in ResourceSpace.';
                        echo 'ERROR: Resource ' . $resourceId . ' not found in ResourceSpace!' . PHP_EOL;
                    } else if (trim((string) $assetId) === '') {
                        $this->failResourceProcessing(
                            $resourceId,
                            'Cannot create the meemoo asset URL from the OAI-PMH record.',
                            $resourceMetadata[$this->resourceSpaceMetadataFields['offload_error']] ?? ''
                        );
                    } else if (empty($imageUrl)) {
                        $this->failResourceProcessing(
                            $resourceId,
                            'Cannot create the meemoo original download URL from the OAI-PMH record.',
                            $resourceMetadata[$this->resourceSpaceMetadataFields['offload_error']] ?? ''
                        );
                    } else {
                        $statusKey = $this->offloadStatusField['key'];
                        $sentAt = $this->awaitingConfirmation[$resourceId][$archivedMd5] ?? false;
                        if (is_int($sentAt) && !$this->dryRun) {
                            // FTP succeeded even if writing the receipt to ResourceSpace failed.
                            $deliveryFields = $this->resourceSpace->getDeliveryFields((int) $resourceId, $resourceMetadata,
                                $this->resourceSpaceMetadataFields['offload_timestamp_resource'], $sentAt, $archivedMd5);
                            foreach ($deliveryFields as $field => $value) {
                                if (($resourceMetadata[$field] ?? '') !== $value && !$this->resourceSpace->updateFieldVerified($resourceId, $field, $value)) {
                                    $this->failResourceProcessing($resourceId, 'Could not restore delivery field ' . $field . ' in ResourceSpace.',
                                        $resourceMetadata[$this->resourceSpaceMetadataFields['offload_error']] ?? '');
                                    return;
                                }
                                $resourceMetadata[$field] = $value;
                            }
                            // The previous version can still show as Offloaded after a failed Pending write.
                            $values = $this->offloadStatusField['values'];
                            $status = $resourceMetadata[$statusKey] ?? '';
                            if ($status === $values['offloaded'] || $status === $values['offloaded_but_keep_original']) {
                                $resourceMetadata[$statusKey] = $values[$status === $values['offloaded'] ? 'offload_pending' : 'offload_pending_but_keep_original'];
                            }
                        }

                        $updatedAssetUrl = false;
                        $updatedImageUrl = false;
                        $updatedStatus = false;
                        $replacementCompleted = false;

                        if (!empty($resourceMetadata[$statusKey])) {
                            $existingAssetUrl = $resourceMetadata[$this->resourceSpaceMetadataFields['meemoo_asset_url']] ?? '';
                            $newAssetUrl = null;
                            if (empty($existingAssetUrl)) {
                                $updatedAssetUrl = true;
                                $newAssetUrl = $assetUrl;
                            } else if (!$this->containsUrl($existingAssetUrl, $assetUrl)) {
                                $updatedAssetUrl = true;
                                $newAssetUrl = $existingAssetUrl . PHP_EOL . PHP_EOL . $assetUrl;
                            }
                            if (!$this->dryRun && $newAssetUrl !== null
                                && !$this->resourceSpace->updateFieldVerified($resourceId, $this->resourceSpaceMetadataFields['meemoo_asset_url'], $newAssetUrl)) {
                                $this->failResourceProcessing(
                                    $resourceId,
                                    'Could not write the meemoo asset URL to ResourceSpace.',
                                    $resourceMetadata[$this->resourceSpaceMetadataFields['offload_error']] ?? ''
                                );
                                return;
                            }

                            $existingOriginalUrl = $resourceMetadata[$this->resourceSpaceMetadataFields['meemoo_image_url']] ?? '';
                            $newOriginalUrl = null;
                            if (empty($existingOriginalUrl)) {
                                $updatedImageUrl = true;
                                $newOriginalUrl = $imageUrl;
                            } else if (!$this->containsUrl($existingOriginalUrl, $imageUrl)) {
                                $updatedImageUrl = true;
                                $newOriginalUrl = $existingOriginalUrl . PHP_EOL . PHP_EOL . $imageUrl;
                            }
                            if (!$this->dryRun && $newOriginalUrl !== null
                                && !$this->resourceSpace->updateFieldVerified($resourceId, $this->resourceSpaceMetadataFields['meemoo_image_url'], $newOriginalUrl)) {
                                $this->failResourceProcessing(
                                    $resourceId,
                                    'Could not write the meemoo original download URL to ResourceSpace.',
                                    $resourceMetadata[$this->resourceSpaceMetadataFields['offload_error']] ?? ''
                                );
                                return;
                            }

                            $finalizationStatuses = array_intersect_key($this->offloadStatusField['values'], array_flip([
                                'offload', 'offload_pending', 'offload_failed',
                                'offload_but_keep_original', 'offload_pending_but_keep_original', 'offload_failed_but_keep_original',
                            ]));
                            if (!$this->dryRun && in_array($resourceMetadata[$statusKey], $finalizationStatuses, true)
                                && !$this->resourceSpace->isReplacementFilename($resourceId, $resourceMetadata['originalfilename'] ?? null)) {
                                $safetyError = $this->getOriginalFilenameError($resourceMetadata['originalfilename'] ?? null);
                                if ($safetyError !== null) {
                                    $this->failResourceProcessing($resourceId, $safetyError,
                                        $resourceMetadata[$this->resourceSpaceMetadataFields['offload_error']] ?? '');
                                    return;
                                }
                                if (!$this->canFinalizeOriginal((int) $resourceId, $resourceMetadata, $archivedMd5)) {
                                    return;
                                }
                            }

                            if ($resourceMetadata[$statusKey] == $this->offloadStatusField['values']['offload']
                                || $resourceMetadata[$statusKey] == $this->offloadStatusField['values']['offload_pending']
                                || $resourceMetadata[$statusKey] == $this->offloadStatusField['values']['offload_failed']) {
                                $updatedStatus = true;
                                if(!$this->dryRun) {
                                    if ($this->deleteOriginals) {
                                        $result = $this->resourceSpace->replaceOriginal($resourceId, $resourceMetadata['originalfilename'] ?? null, $this->entityManager);
                                        $replaceMessage = is_string($result['message'] ?? null)
                                            ? $result['message']
                                            : json_encode($result['message'] ?? null, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                                        if (($result['status'] ?? false) !== true) {
                                            $this->failResourceProcessing(
                                                $resourceId,
                                                'Error replacing original: ' . $replaceMessage,
                                                $resourceMetadata[$this->resourceSpaceMetadataFields['offload_error']] ?? ''
                                            );
                                            return;
                                        }
                                        $replacementCompleted = true;
                                        echo 'Replaced resource ' . $resourceId . ' original file: ' . $replaceMessage . PHP_EOL;
                                    }
                                    if (!$this->clearProcessingError(
                                        $resourceId,
                                        $resourceMetadata[$this->resourceSpaceMetadataFields['offload_error']] ?? ''
                                    )) {
                                        return;
                                    }
                                    if (!$this->resourceSpace->updateFieldVerified($resourceId, $statusKey, $this->offloadStatusField['values']['offloaded'])) {
                                        $this->failResourceProcessing(
                                            $resourceId,
                                            'All meemoo data was processed, but the final Offloaded status could not be written to ResourceSpace.',
                                            ''
                                        );
                                        return;
                                    }
                                }
                            } else if ($resourceMetadata[$statusKey] == $this->offloadStatusField['values']['offload_but_keep_original']
                                || $resourceMetadata[$statusKey] == $this->offloadStatusField['values']['offload_pending_but_keep_original']
                                || $resourceMetadata[$statusKey] == $this->offloadStatusField['values']['offload_failed_but_keep_original']) {
                                $updatedStatus = true;
                                if(!$this->dryRun) {
                                    if (!$this->clearProcessingError(
                                        $resourceId,
                                        $resourceMetadata[$this->resourceSpaceMetadataFields['offload_error']] ?? ''
                                    )) {
                                        return;
                                    }
                                    if (!$this->resourceSpace->updateFieldVerified($resourceId, $statusKey, $this->offloadStatusField['values']['offloaded_but_keep_original'])) {
                                        $this->failResourceProcessing(
                                            $resourceId,
                                            'All meemoo data was processed, but the final Offloaded status could not be written to ResourceSpace.',
                                            ''
                                        );
                                        return;
                                    }
                                }
                            }
                        }
                        if (!$this->dryRun && ($updatedStatus || (
                            in_array($resourceMetadata[$statusKey] ?? '', [
                                $this->offloadStatusField['values']['offloaded'],
                                $this->offloadStatusField['values']['offloaded_but_keep_original'],
                            ], true)
                            && empty($resourceMetadata[$this->resourceSpaceMetadataFields['offload_error']])
                        ))) {
                            $receiptState = $knownChecksums[$archivedMd5]['file_state'] ?? null;
                            if (is_int($sentAt) || in_array($receiptState, [FileChecksum::PENDING, FileChecksum::VERIFY_PENDING], true)
                                || isset($this->queuedNewOriginals[$resourceId])) {
                                if (!$this->setConfirmedDeliveryState((int) $resourceId, $archivedMd5, FileChecksum::ARCHIVED)) {
                                    return;
                                }
                                $this->knownOffloadChecksumsByResource[$resourceId][$archivedMd5]['file_state'] = FileChecksum::ARCHIVED;
                                unset($this->queuedNewOriginals[$resourceId]);
                                // Keep the expected version in memory for the rest of this harvest.
                                // An older record may appear later in the same response.
                                $this->awaitingConfirmation[$resourceId][$archivedMd5] = false;
                            }
                            unset($this->resourcesAwaitingFinalization[$resourceId]);
                            if ($updatedStatus) {
                                // Unlike resourcesProcessed, this is written only after every
                                // required local step succeeded. Keep the evidence for the file
                                // we actually finalized when other archive versions occur later.
                                $this->finalizedUploads[$resourceId] = [
                                    'collection' => $collection,
                                    'archive_md5' => $archivedMd5,
                                    'asset_url' => $assetUrl,
                                    'image_url' => $imageUrl,
                                    'source_filename' => $resourceMetadata['originalfilename'] ?? '',
                                    'offload_time' => trim((string) ($resourceMetadata[$this->resourceSpaceMetadataFields['offload_timestamp_resource']] ?? '')),
                                    'replacement_completed' => $replacementCompleted,
                                ];
                            }
                        } elseif (!$this->dryRun) {
                            $status = $resourceMetadata[$statusKey] ?? '';
                            $this->resourcesAwaitingFinalization[$resourceId]['reason'] = empty($status)
                                ? 'ResourceSpace offload status is empty.'
                                : (in_array($status, [
                                    $this->offloadStatusField['values']['offloaded'],
                                    $this->offloadStatusField['values']['offloaded_but_keep_original'],
                                ], true)
                                    ? 'ResourceSpace has a final offload status, but its offload error is not empty.'
                                    : 'ResourceSpace offload status is not handled by automatic finalization.');
                        }
                        if ($this->verbose) {
                            echo ($this->dryRun ? ' DRY RUN - ' : '')
                                . 'Resource ' . $resourceId . ' has been processed by meemoo'
                                . ($updatedStatus ? ' - updated status' : ' - no-op status')
                                . ($updatedAssetUrl ? ' - updated asset URL ' . $assetUrl : ' - no-op asset URL')
                                . ($updatedImageUrl ? ' - updated image URL ' . $imageUrl : ' - no-op image URL')
                                . PHP_EOL;
        /*                    echo 'Resource ' . $resourceId . ' has asset URL: ' . $assetUrl . PHP_EOL;
                            echo 'Resource ' . $resourceId . ' has image URL: ' . $imageUrl . PHP_EOL;
                            echo 'Resource ' . $resourceId . ' already has status ' . $resourceMetadata[$statusKey] . PHP_EOL;
                            $statusKey = $this->offloadStatusField['key'];
                            if ($resourceMetadata[$statusKey] == $this->offloadStatusField['values']['offload'] || $resourceMetadata[$statusKey] == $this->offloadStatusField['values']['offload_pending']
                                || $resourceMetadata[$statusKey] == $this->offloadStatusField['values']['offload_failed']) {
                                echo 'Set resource ' . $resourceId . ' status from ' . $resourceMetadata[$statusKey] . ' to ' . $this->offloadStatusField['values']['offloaded'] . PHP_EOL;
                            } else if ($resourceMetadata[$statusKey] == $this->offloadStatusField['values']['offload_but_keep_original'] || $resourceMetadata[$statusKey] == $this->offloadStatusField['values']['offload_pending_but_keep_original']
                                || $resourceMetadata[$statusKey] == $this->offloadStatusField['values']['offload_failed_but_keep_original']) {
                                echo 'Set resource ' . $resourceId . ' status from ' . $resourceMetadata[$statusKey] . ' to ' . $this->offloadStatusField['values']['offloaded_but_keep_original'] . PHP_EOL;
                            }*/
                        }

                    }
                }
    }

    private function canFinalizeOriginal(int $id, array $metadata, string $md5): bool
    {
        $values = $this->offloadStatusField['values'];
        $statusKey = $this->offloadStatusField['key'];
        $status = $metadata[$statusKey];
        $failed = in_array($status, [$values['offload_failed'], $values['offload_failed_but_keep_original']], true);
        $errorField = $this->resourceSpaceMetadataFields['offload_error'];
        $error = $metadata[$errorField] ?? '';
        $receipt = $this->knownOffloadChecksumsByResource[$id][$md5];
        $sentAt = $this->awaitingConfirmation[$id][$md5] ?? false;
        $storedMd5 = strtolower(trim($metadata['md5checksum'] ?? ''));
        $receipt['file_checksum'] = $md5;
        $receipt['uploaded_at'] ??= $sentAt ?: null;
        if ($receipt['uploaded_at'] === null && $storedMd5 === $md5) {
            $receipt['uploaded_at'] = strtotime($metadata[$this->resourceSpaceMetadataFields['offload_timestamp_resource']] ?? '') ?: null;
        }
        $receipt['file_state'] ??= null;

        // A historic timeout can be confirmed before the upload task gets to restore it.
        $unidentifiedTimeout = $failed && !is_int($sentAt) && $this->resourceSpace->isUnresolvedDeliveryError($id, $error)
            && $storedMd5 !== $md5;
        $matches = null;
        if (!$unidentifiedTimeout) {
            $forceCheck = $failed || $receipt['file_state'] === FileChecksum::VERIFY_PENDING;
            $fileModified = $forceCheck ? null : $this->resourceSpace->getFileModified($id);
            $matches = $this->resourceSpace->originalMatchesUpload($id, $metadata['originalfilename'], $receipt, $fileModified);
        }
        if ($matches === true) {
            return true;
        }
        // Keep verifying this receipt across retries, even if a ResourceSpace write fails.
        if (!$unidentifiedTimeout && $receipt['file_state'] !== FileChecksum::VERIFY_PENDING) {
            $sentAt = $receipt['uploaded_at'] === null ? null : (int) $receipt['uploaded_at'];
            if (!$this->setConfirmedDeliveryState($id, $md5, FileChecksum::VERIFY_PENDING, $sentAt)) {
                return false;
            }
            $this->knownOffloadChecksumsByResource[$id][$md5]['file_state'] = FileChecksum::VERIFY_PENDING;
            $this->awaitingConfirmation[$id][$md5] = $sentAt ?? false;
        }
        if ($matches === null) {
            $this->resourcesAwaitingFinalization[$id]['reason'] = ResourceSpace::ORIGINAL_UNVERIFIED;
            if (!$this->resourceSpace->warnUnverifiedOriginal($id, $errorField, $error)) {
                $this->processError = true;
            }
            return false;
        }

        $keepOriginal = in_array($status, [$values['offload_but_keep_original'], $values['offload_pending_but_keep_original'],
            $values['offload_failed_but_keep_original']], true);
        $ready = $values[$keepOriginal ? 'offload_but_keep_original' : 'offload'];
        if (!$this->clearProcessingError($id, $error)) {
            return false;
        }
        if (!$this->resourceSpace->updateFieldVerified($id, $statusKey, $ready)) {
            $this->failResourceProcessing($id, 'Could not queue the new ResourceSpace original for offload.');
            return false;
        }
        if ($this->setConfirmedDeliveryState($id, $md5, FileChecksum::NEW_ORIGINAL)) {
            $this->knownOffloadChecksumsByResource[$id][$md5]['file_state'] = FileChecksum::NEW_ORIGINAL;
            $this->queuedNewOriginals[$id] = true;
            unset($this->awaitingConfirmation[$id], $this->resourcesAwaitingFinalization[$id]);
            echo 'Resource ' . $id . ': meemoo confirmed the previous file. The new original is queued for offload.' . PHP_EOL;
        }
        return false;
    }

    private function setConfirmedDeliveryState(int $resourceId, string $md5, string $state, ?int $sentAt = null): bool
    {
        $db = $this->entityManager->getConnection();
        $match = 'file_checksum = ?';
        $parameters = [$state, $sentAt, $resourceId, $md5];
        if ($state === FileChecksum::ARCHIVED) {
            // Close the handoff from the previous version together with this delivery.
            $match = '(file_checksum = ? OR file_state = ?)';
            $parameters[] = FileChecksum::NEW_ORIGINAL;
        }
        // The database connection can expire during a large harvest. The update is idempotent.
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            try {
                $db->executeStatement(
                    'UPDATE file_checksums SET file_state = ?, uploaded_at = COALESCE(uploaded_at, ?) WHERE resource_id = ? AND ' . $match,
                    $parameters
                );
                return true;
            } catch (ConnectionException $e) {
                $db->close();
                if ($attempt === 2) {
                    $this->failResourceProcessing($resourceId, 'Could not confirm the delivery in the connector database.');
                    $this->verboseLog($e->getMessage());
                }
            }
        }
        return false;
    }

    private function reportTargetedResourceStatus(int $resourceId): void
    {
        if ($this->coverageError) {
            echo 'RESULT: The current meemoo status of resource ' . $resourceId
                . ' could not be determined because the OAI-PMH harvest was incomplete.' . PHP_EOL;
            return;
        }

        $resourceIdString = (string) $resourceId;
        $statuses = array_keys($this->observedArchiveStatuses[$resourceIdString] ?? []);
        $statusText = $statuses === [] ? 'none' : implode(', ', $statuses);

        if (in_array($resourceIdString, $this->resourcesProcessed, true)) {
            echo 'RESULT: Resource ' . $resourceId
                . ' has an ID+MD5-verified completed meemoo record (observed archive status: '
                . $statusText . ').' . PHP_EOL;
            return;
        }

        if (isset($this->md5VerifiedResourceIds[$resourceIdString])) {
            echo 'RESULT: Resource ' . $resourceId
                . ' was found with a matching MD5, but has no completed meemoo record '
                . '(observed archive status: ' . $statusText . ').' . PHP_EOL;
            return;
        }

        if ($statuses !== []) {
            echo 'RESULT: OAI-PMH record(s) containing ResourceSpace ID ' . $resourceId
                . ' were found, but none matched the stored upload MD5 '
                . '(observed archive status: ' . $statusText . ').' . PHP_EOL;
            return;
        }

        echo 'RESULT: No OAI-PMH record containing ResourceSpace ID ' . $resourceId
            . ' was found in the selected window.' . PHP_EOL;
    }

    private function failResourceProcessing($resourceId, string $message, $currentError = ''): void
    {
        if (isset($this->resourcesAwaitingFinalization[$resourceId])) {
            $this->resourcesAwaitingFinalization[$resourceId]['reason'] = $message;
        }
        echo 'ERROR at resource ' . $resourceId . ': ' . $message . PHP_EOL;
        $this->processError = true;

        if ($this->dryRun) {
            return;
        }

        if (!$this->resourceSpace->updateErrorVerified(
            $resourceId,
            $this->resourceSpaceMetadataFields['offload_error'],
            $message,
            $currentError,
            true
        )) {
            echo 'ERROR at resource ' . $resourceId . ': the processing error could not be written to ResourceSpace.' . PHP_EOL;
        }
    }

    private function getOriginalFilenameError($originalFilename): ?string
    {
        if (!is_string($originalFilename) || trim($originalFilename) === '') {
            return 'Cannot safely replace the original because its filename is missing.';
        }

        $extension = strtolower(pathinfo($originalFilename, PATHINFO_EXTENSION));
        if ($extension === '') {
            return 'Cannot safely replace the original because its file extension is missing.';
        }

        return null;
    }

    private function containsUrl(string $storedUrls, string $candidateUrl): bool
    {
        $urls = preg_split('/\R+/', $storedUrls) ?: [];
        foreach ($urls as $url) {
            if (trim($url) === $candidateUrl) {
                return true;
            }
        }
        return false;
    }

    private function clearProcessingError($resourceId, $currentError = ''): bool
    {
        if ($this->dryRun) {
            return true;
        }

        if ($this->resourceSpace->updateErrorVerified(
            $resourceId,
            $this->resourceSpaceMetadataFields['offload_error'],
            '',
            $currentError
        )) {
            return true;
        }

        if (isset($this->resourcesAwaitingFinalization[$resourceId])) {
            $this->resourcesAwaitingFinalization[$resourceId]['reason'] = 'The previous processing error could not be cleared in ResourceSpace.';
        }
        echo 'ERROR at resource ' . $resourceId . ': the previous processing error could not be cleared in ResourceSpace.' . PHP_EOL;
        $this->processError = true;
        return false;
    }

    private function processMissingResources($collections, $collectionKey): void
    {
        $offloadStatusFilter = array($this->offloadStatusField['values']['offload_pending'], $this->offloadStatusField['values']['offload_pending_but_keep_original']);
        $statusKey = $this->offloadStatusField['key'];
        $checkedResources = array();

        // Loop through all collections
        foreach($collections as $collection) {
            $this->verboseLog('Checking missing resources for collection ' . $collection . '.');
            $checkedResourceCount = 0;

            foreach($offloadStatusFilter as $statusFilter) {
                $this->verboseLog('Searching ResourceSpace resources for ' . $collection . ' with status "' . $statusFilter . '".');
                $allResources = $this->resourceSpace->getAllResources(urlencode('"' . $collectionKey . ':' . $collection . '" "' . $statusKey . ':' . $statusFilter . '"'));
                if(!is_array($allResources)) {
                    echo 'ERROR: Could not retrieve ResourceSpace resources for ' . $collection . ' with status "' . $statusFilter . '".' . PHP_EOL;
                    $this->processError = true;
                    $this->coverageError = true;
                    continue;
                }

                $this->verboseLog('Fetched ' . count($allResources) . ' ResourceSpace candidate resources for ' . $collection . ' with status "' . $statusFilter . '".');

                // Loop through all resources in this collection/status search
                foreach($allResources as $resourceInfo) {
                    $resourceId = $resourceInfo['ref'];
                    if(in_array($resourceId, $checkedResources)) {
                        continue;
                    }
                    $checkedResources[] = $resourceId;

                    $checkedResourceCount++;
                    if($checkedResourceCount === 1 || $checkedResourceCount % 100 === 0) {
                        $this->verboseLog('Checking ResourceSpace pending candidate ' . $checkedResourceCount . ' for ' . $collection . '.');
                    }

                    if (in_array((string) $resourceId, $this->resourcesProcessed, true)) {
                        continue;
                    }

                    // Get this resource's metadata, but only if it has an appropriate offloadStatus
                    $metadataReadFailed = false;
                    $resourceMetadata = $this->resourceSpace->getResourceMetadataIfFieldContains(
                        $resourceId,
                        $statusKey,
                        $offloadStatusFilter,
                        $metadataReadFailed
                    );
                    if ($metadataReadFailed) {
                        echo 'ERROR: Could not retrieve ResourceSpace metadata for pending resource ' . $resourceId . '.' . PHP_EOL;
                        $this->processError = true;
                        continue;
                    }
                    if($resourceMetadata != null) {
                        // A reused delivery can already have a link older than the OAI date window.
                        if (!in_array((string) $resourceId, $this->resourcesSeen, true)
                            && $this->processPreviouslyLinkedDelivery((string) $resourceId, $collection, $resourceMetadata)) {
                            continue;
                        }
                        $pendingAgeSeconds = $this->getPendingAgeSeconds($resourceMetadata);
                        if ($pendingAgeSeconds === null) {
                            $this->recordPendingAgeError($resourceId, $resourceMetadata);
                            continue;
                        }

                        $resourceIdString = (string) $resourceId;
                        $archiveStatus = $this->resourceArchiveStatuses[$resourceIdString] ?? null;
                        $checksumMismatch = $this->resourceChecksumMismatches[$resourceIdString] ?? null;
                        if ($pendingAgeSeconds < $this->pendingProcessingGraceSeconds) {
                            if ($checksumMismatch !== null) {
                                echo 'Resource ' . $resourceId
                                    . ' remains pending because an OAI-PMH record with the same ID did not pass MD5 verification.'
                                    . PHP_EOL;
                            } else if (in_array($resourceIdString, $this->resourcesSeen, true)) {
                                echo 'Resource ' . $resourceId . ' remains pending while meemoo processes it (archive status: '
                                    . ($archiveStatus === null || $archiveStatus === '' ? 'unknown' : $archiveStatus)
                                    . ').' . PHP_EOL;
                            } else {
                                echo 'Resource ' . $resourceId
                                    . ' remains pending while its meemoo record becomes available.' . PHP_EOL;
                            }
                            continue;
                        }

                        $graceHours = (int) ($this->pendingProcessingGraceSeconds / 3600);
                        $this->warnOverduePending($resourceId, $resourceMetadata, $graceHours);
                    }
                }
            }

            $this->verboseLog('Finished missing-resource check for ' . $collection . ' (' . $checkedResourceCount . ' resources).');
        }
    }

    private function processPreviouslyLinkedDelivery(string $id, string $collection, array $metadata): bool
    {
        $md5 = strtolower(trim((string) ($metadata['md5checksum'] ?? '')));
        $urls = trim($metadata[$this->resourceSpaceMetadataFields['meemoo_asset_url']] ?? '');
        if ($urls === '' || !isset($this->knownOffloadChecksumsByResource[$id][$md5], $this->collectionEndpoints[$collection])) {
            return false;
        }

        $config = $this->params->get('oai_pmh_api');
        foreach (preg_split('/\s+/', $urls) as $url) {
            $assetId = rawurldecode(basename($url));
            try {
                $response = $this->collectionEndpoints[$collection]->getRecord($assetId, $config['metadata_prefix']);
                $record = $response->GetRecord->record;
                if (!isset($record->metadata) || trim((string) $record->header->identifier) !== $assetId) {
                    continue;
                }
                $records = $this->extractHarvestedRecords($collection, $assetId,
                    $record->metadata->children($config['namespace'], true),
                    $config['resource_data_xpath'] . '/' . $config['resourcespace_id'], $config['media_id_xpath'],
                    $config['archive_status_xpath'], $config['archive_md5_xpath'] ?? XMLUtil::PRESERVATION_MD5_XPATH);
            } catch (\Exception $e) {
                $this->verboseLog('Could not verify linked archive record ' . $assetId . ': ' . $e->getMessage());
                continue;
            }
            foreach ($records as $candidate) {
                if ($candidate['resource_id'] === $id && $candidate['archive_md5'] === $md5) {
                    $this->processHarvestedRecord($candidate, $config['completed_status']);
                    if (in_array($id, $this->resourcesProcessed, true)) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    private function getPendingAgeSeconds(array $resourceMetadata): ?int
    {
        $offloadTimestampKey = $this->resourceSpaceMetadataFields['offload_timestamp_resource'];
        $offloadTimestamp = trim((string) ($resourceMetadata[$offloadTimestampKey] ?? ''));
        if ($offloadTimestamp === '') {
            return null;
        }

        try {
            $offloadDateTime = new DateTime($offloadTimestamp, new DateTimeZone('UTC'));
        } catch (Exception) {
            return null;
        }

        return max(0, time() - $offloadDateTime->getTimestamp());
    }

    private function recordPendingAgeError($resourceId, array $resourceMetadata): void
    {
        $message = 'Cannot determine how long this resource has been pending because its offload time is missing or invalid.';
        echo 'ERROR at resource ' . $resourceId . ': ' . $message . PHP_EOL;
        $this->processError = true;

        if ($this->dryRun) {
            return;
        }

        if (!$this->resourceSpace->updateErrorVerified(
            $resourceId,
            $this->resourceSpaceMetadataFields['offload_error'],
            $message,
            $resourceMetadata[$this->resourceSpaceMetadataFields['offload_error']] ?? '',
            true
        )) {
            echo 'ERROR at resource ' . $resourceId
                . ': the missing offload-time error could not be written to ResourceSpace.' . PHP_EOL;
        }
    }

    private function warnOverduePending($resourceId, array $resourceMetadata, int $graceHours): void
    {
        $errorField = $this->resourceSpaceMetadataFields['offload_error'];
        $current = $resourceMetadata[$errorField] ?? '';
        // An existing error (for example a failed replacement) is more actionable.
        if (trim((string) $current) !== '') {
            return;
        }
        if ($graceHours % 24 === 0) {
            $days = intdiv($graceHours, 24);
            $duration = $days . ($days === 1 ? ' day' : ' days');
        } else {
            $duration = $graceHours . ($graceHours === 1 ? ' hour' : ' hours');
        }
        $message = 'Still awaiting archive confirmation after ' . $duration
            . '. Check this delivery with meemoo. The resource remains Pending.';
        echo 'WARNING at resource ' . $resourceId . ': ' . $message . PHP_EOL;
        if (!$this->dryRun && !$this->resourceSpace->updateErrorVerified($resourceId, $errorField, $message, $current, true)) {
            echo 'ERROR at resource ' . $resourceId . ': could not record the pending warning.' . PHP_EOL;
            $this->processError = true;
        }
    }
}

<?php

declare(strict_types=1);

// Exercise upload ordering and persistence with local SQLite and fake service boundaries.
// This script never loads connector.yml, .env or any live credentials.
require dirname(__DIR__) . '/vendor/autoload.php';

use App\Command\OffloadResourcesCommand;
use App\Command\ProcessOffloadedResourcesCommand;
use App\Entity\FileChecksum;
use App\ResourceSpace\ResourceSpace;
use App\Util\FtpUtil;
use App\Util\OffloadLock;
use App\Util\RestApi;
use App\Util\TiffImageChecksum;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Phpoaipmh\Endpoint;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function put(object $object, string $property, mixed $value): void
{
    (new ReflectionProperty($object, $property))->setValue($object, $value);
}

function call(object $object, string $method, mixed ...$arguments): mixed
{
    return (new ReflectionMethod($object, $method))->invoke($object, ...$arguments);
}

// The real replacement code normally checks its preview URL with an HTTP HEAD request.
final class LocalPreviewUrl
{
    public static function urlExists($url): bool { return is_file($url); }
}
class_alias(LocalPreviewUrl::class, App\Util\HttpUtil::class);

final class OfflineResourceSpace extends ResourceSpace
{
    public array $fields = [];
    public ?string $localOriginal = null;
    public ?string $failedField = null;
    public ?string $metadataChangedAt = null;
    public ?int $fileModified = null;
    public array $replacements = [];
    public int $downloads = 0;
    public ?Closure $afterDownload = null;

    public function __construct() { (new ReflectionProperty(ResourceSpace::class, 'allImageTypes'))->setValue($this, ['hpr']); }
    public function getRawResourceFieldData($id, ?bool &$requestFailed = null): mixed
    {
        $requestFailed = false;
        return $this->fields;
    }
    public function getResourceFieldDataAsAssocArray($data): array { return $data; }
    public function getFileModified(int $id): ?int { return $this->fileModified; }
    public function getAllResources($search): mixed
    {
        $search = urldecode($search);
        $row = ['ref' => 87573, 'file_modified' => $this->fileModified === null ? '' : gmdate(DATE_ATOM, $this->fileModified)];
        if ($search === '!hasdata148') {
            return empty($this->fields['error']) ? [] : [$row];
        }
        return $search === '"publisher:FOMU" "status:' . $this->fields['status'] . '"' ? [$row] : [];
    }
    public function getResourceMetadataIfFieldContains($id, $fieldName, $filter, ?bool &$requestFailed = null): ?array
    {
        $requestFailed = false;
        return in_array($this->fields[$fieldName], $filter, true) ? $this->fields : null;
    }
    public function getResourceUrl($id, $extension): mixed { return $this->localOriginal; }
    public function downloadFileVerified(string $sourceUrl, string $destinationPath): bool
    {
        check($sourceUrl === $this->localOriginal && is_file($sourceUrl), 'Use only the local fixture.');
        $this->downloads++;
        $copied = copy($sourceUrl, $destinationPath);
        if ($copied && $this->afterDownload !== null) {
            ($this->afterDownload)();
        }
        return $copied;
    }
    public function replaceOriginal($id, $originalFilename, $entityManager, ?callable $verifyCurrentOriginal = null): array
    {
        if ($verifyCurrentOriginal !== null && ($error = $verifyCurrentOriginal()) !== null) {
            return ['status' => false, 'message' => $error];
        }
        $this->replacements[] = md5_file($this->localOriginal);
        $this->fields['originalfilename'] = $id . 'hpr_photo.jpg';
        return ['status' => true, 'message' => 'Fixture replacement.'];
    }
    public function didRelevantMetadataChange($id, $since, $fields, ?bool &$requestFailed = null): bool
    {
        $requestFailed = false;
        return $this->metadataChangedAt !== null && $this->metadataChangedAt >= $since;
    }
    public function updateField($id, $field, $value, $nodeValue = false, $prependTimestamp = false): mixed
    {
        $this->fields[$field] = $value;
        return true;
    }
    public function updateFieldVerified($id, $field, $value, $attempts = 3): bool
    {
        return $field !== $this->failedField && $this->updateField($id, $field, $value);
    }
    public function updateError($id, $field, $value, $resourceMetadata, $nodeValue = false, $prependTimestamp = false): mixed
    {
        return $this->updateField($id, $field, $value);
    }
}

final class OfflineFtp extends FtpUtil
{
    public array $transfers = [];

    public function __construct(private Connection $connection, private array $results, private int $priorUploads = 0) {}
    public function uploadFile($collection, $localFilename, $remoteFilename): bool
    {
        check((int) $this->connection->fetchOne('SELECT COUNT(*) FROM file_checksums') === $this->priorUploads,
            'An upload must not be recorded before both file transfers succeed.');
        $this->transfers[] = $remoteFilename;
        return array_shift($this->results) ?? false;
    }
}

final class OfflineArchive extends Endpoint
{
    public function __construct(private string|array $md5, private string $status = 'completed', private int $resourceId = 87573) {}
    public function getRecord($identifier, $metadataPrefix)
    {
        $md5 = is_array($this->md5) ? $this->md5[$identifier] : $this->md5;
        return simplexml_load_string('<OAI-PMH xmlns:mh="urn:fixture"><GetRecord><record><metadata>'
            . '<mh:asset xmlns:mh="urn:fixture"><fragment>' . $identifier . '</fragment><status>' . $this->status . '</status>'
            . '<data><resource_id>' . $this->resourceId . '</resource_id>'
            . ($md5 === '' ? '' : '<md5>' . $md5 . '</md5>')
            . '<title>Fixture</title><description>Offline fixture</description></data></mh:asset>'
            . '</metadata></record></GetRecord></OAI-PMH>');
    }
}

final class OfflineRest extends RestApi
{
    public array $updates = [];
    public function __construct() {}
    public function updateMetadata($collection, $fragmentId, $jsonQuery): bool
    {
        $this->updates[$fragmentId] = json_decode($jsonQuery, true, flags: JSON_THROW_ON_ERROR);
        return true;
    }
}

function statusField(): array
{
    $statuses = ['offload', 'offloaded', 'offload_failed', 'offload_pending', 'offload_but_keep_original',
        'offload_failed_but_keep_original', 'offloaded_but_keep_original', 'offload_pending_but_keep_original', 'offloaded_now_delete_original'];
    return ['key' => 'status', 'values' => array_combine($statuses, $statuses)];
}

function command(EntityManager $entityManager, OfflineResourceSpace $rs, OfflineFtp $ftp): OffloadResourcesCommand
{
    $command = (new ReflectionClass(OffloadResourcesCommand::class))->newInstanceWithoutConstructor();
    foreach ([
        'entityManager' => $entityManager, 'resourceSpace' => $rs, 'ftpUtil' => $ftp,
        'dryRun' => false, 'errorField' => 'error', 'verbose' => false, 'forceUpdateMetadata' => false,
        'lastOffloadTimestamp' => 0, 'lastMetadataTemplateChange' => 0, 'relevantResourceSpaceFields' => ['credit'],
        'conversionTable' => [], 'digitizationPartners' => [], 'relevantMetadataFields' => ['credit'],
        'supportedExtensions' => ['jpg', 'jpeg', 'tif', 'tiff', 'jp2'],
        'offloadStatusField' => statusField(),
        'resourceSpaceMetadataFields' => ['offload_timestamp_resource' => 'file_time', 'offload_timestamp_metadata' => 'metadata_time',
            'meemoo_asset_url' => 'asset', 'meemoo_image_url' => 'image'],
        'oaiPmhApi' => ['url' => 'https://offline.invalid/oai', 'metadata_prefix' => 'fixture', 'namespace' => 'mh',
            'fragment_id_xpath' => '//fragment', 'resource_data_xpath' => '//data', 'archive_md5_xpath' => 'data/md5',
            'archive_status_xpath' => 'status', 'completed_status' => ['completed'], 'resourcespace_id' => 'resource_id',
            'title' => 'title', 'description' => 'description'],
    ] as $property => $value) {
        put($command, $property, $value);
    }
    return $command;
}

// Each confirmation starts a fresh processor, as it would in the next scheduled run.
function confirm(EntityManager $em, OfflineResourceSpace $rs, string $md5): void
{
    $command = (new ReflectionClass(ProcessOffloadedResourcesCommand::class))->newInstanceWithoutConstructor();
    foreach ([
        'entityManager' => $em, 'resourceSpace' => $rs, 'dryRun' => false, 'verbose' => false,
        'deleteOriginals' => true, 'offloadStatusField' => statusField(), 'connectorUrl' => 'https://offline.invalid/',
        'resourceSpaceMetadataFields' => ['offload_timestamp_resource' => 'file_time', 'offload_error' => 'error',
            'meemoo_asset_url' => 'asset', 'meemoo_image_url' => 'image'],
        'resourcesProcessed' => [], 'resourcesSeen' => [],
    ] as $property => $value) {
        put($command, $property, $value);
    }
    check(call($command, 'loadKnownOffloadChecksums'), 'Could not load upload receipts.');
    call($command, 'rememberLegacyPendingVersion', 87573, $rs->fields);
    call($command, 'processHarvestedRecord', [
        'collection' => 'FOMU', 'asset_id' => $md5, 'media_id' => 'media-' . $md5,
        'resource_id' => '87573', 'archive_status' => 'completed', 'archive_md5' => $md5,
    ], ['completed']);
}

TiffImageChecksum::checkRequirements();

$directory = sys_get_temp_dir() . '/offload-upload-' . bin2hex(random_bytes(8));
mkdir($directory);
$connections = [];
try {
    $imageFile = $directory . '/fixture.tif';
    // Opaque local bytes deliberately require no image decoder at this upload boundary.
    file_put_contents($imageFile, "II\x2b\x00\x08\x00\x00\x00fake-upload-payload");
    $md5 = md5_file($imageFile);

    ob_start();
    $locked = OffloadLock::run($directory, static fn () => OffloadLock::run($directory, static fn () => 0));
    ob_end_clean();
    check($locked === 1 && OffloadLock::run($directory, static fn () => 0) === 0, 'Concurrent writers must be excluded and the lock released.');
    unlink($directory . '/.offload.lock');

    $newDatabase = static function () use ($directory, &$connections): EntityManager {
        $connection = DriverManager::getConnection(['driver' => 'sqlite3', 'path' => $directory . '/' . count($connections) . '.sqlite']);
        $connections[] = $connection;
        $connection->executeStatement('CREATE TABLE file_checksums (file_checksum CHAR(32) PRIMARY KEY, resource_id INTEGER NOT NULL,
            tiff_image_md5_v1 CHAR(32) NULL, uploaded_at BIGINT NULL, source_file_modified BIGINT NULL, file_state VARCHAR(16) NULL)');
        $config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__) . '/src/Entity'], true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy());
        $entityManager = new EntityManager($connection, $config);
        // Use the ordinary ORM repository; Symfony's repository factory is not booted in this offline test.
        $entityManager->getClassMetadata(FileChecksum::class)->customRepositoryClassName = null;
        return $entityManager;
    };

    foreach ([
        'failed image upload' => [$imageFile, $md5, [false], false, 1],
        'failed XML upload' => [$imageFile, $md5, [true, false], false, 2],
        'successful upload without an image fingerprint' => [$imageFile, $md5, [true, true], true, 2],
    ] as $name => [$localFile, $uploadMd5, $results, $expected, $transferCount]) {
        $em = $newDatabase();
        $rs = new OfflineResourceSpace();
        $ftp = new OfflineFtp($em->getConnection(), $results);
        $command = command($em, $rs, $ftp);
        $xmlFile = $directory . '/fixture.xml';
        file_put_contents($xmlFile, '<metadata/>');
        ob_start();
        try {
            $result = call($command, 'offloadResource', 87573, ['status' => 'offload', 'originalfilename' => '87573.tif'], $uploadMd5,
                new DOMDocument(), $xmlFile, true, $localFile, '87573.tif', 'FOMU');
        } finally {
            $output = ob_get_clean();
        }
        check($result === $expected, $name . ': unexpected result: ' . $output);
        check(count($ftp->transfers) === $transferCount, $name . ': wrong number of external transfers.');
        check((int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM file_checksums') === ($expected ? 1 : 0),
            $name . ': wrong number of recorded uploads.');
        if ($expected) {
            $stored = $em->find(FileChecksum::class, $md5);
            check($stored->getFileChecksum() === $md5 && $stored->getResourceId() === 87573,
                'The ORM must read the full MD5 and resource ID of the exact uploaded file.');
            check($rs->fields['status'] === 'offload_pending', 'A verified transfer should become pending.');
            check($stored->getAwaitingSince() > 0 && $rs->fields['md5checksum'] === $md5, 'The pending delivery must retain its real file MD5.');
        } else {
            check($rs->fields['error'] !== '' && !isset($rs->fields['file_time']), $name . ': failure must be visible and upload time unchanged.');
        }
        echo 'PASS: ' . $name . "\n";
    }

    $em = $newDatabase();
    $rs = new OfflineResourceSpace();
    $command = command($em, $rs, new OfflineFtp($em->getConnection(), []));
    call($command, 'storeUploadedChecksum', $md5, 87573);
    call($command, 'storeUploadedChecksum', strtoupper($md5), 87573);
    check((int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM file_checksums') === 1, 'A retried database write must be idempotent.');
    foreach ([[87574, $md5], [87573, 'invalid'], [0, $md5]] as [$id, $checksum]) {
        $rejected = false;
        try {
            call($command, 'storeUploadedChecksum', $checksum, $id);
        } catch (RuntimeException) {
            $rejected = true;
        }
        check($rejected, 'Conflicting or invalid upload evidence must be rejected.');
    }
    $legacyMd5 = str_repeat('b', 32);
    $em->getConnection()->insert('file_checksums', ['file_checksum' => $legacyMd5, 'resource_id' => 87573]);
    check($em->find(FileChecksum::class, $legacyMd5)->getResourceId() === 87573, 'Historical uploads need no extra evidence column.');
    $processor = (new ReflectionClass(ProcessOffloadedResourcesCommand::class))->newInstanceWithoutConstructor();
    put($processor, 'entityManager', $em);
    check(call($processor, 'loadKnownOffloadChecksums'), 'The processor must load persisted upload evidence.');
    $knownChecksums = (new ReflectionProperty($processor, 'knownOffloadChecksumsByResource'))->getValue($processor);
    check(isset($knownChecksums[87573][$md5], $knownChecksums[87573][$legacyMd5]),
        'The processor must bind both uploaded full-file MD5s to their resource.');
    echo "PASS: persistence, retry, version binding and legacy rows\n";

    $rs->localOriginal = $imageFile;
    $assetUrl = 'https://offline.invalid/noid:asset';
    put($command, 'oaiPmhEndpoints', ['FOMU' => new OfflineArchive($md5)]);
    check(call($command, 'getManualReplacementSafetyError', 87573, '87573.tif', $assetUrl, 'FOMU') === null,
        'A completed archive record and an exact file match must also work for an old upload without a TIFF fingerprint.');
    $rs->localOriginal = null;
    check(call($command, 'getManualReplacementSafetyError', 87573, '87573.tif', $assetUrl, 'FOMU') !== null,
        'An unreadable current original must block manual replacement even when the archive receipt matches.');
    $rs->localOriginal = $imageFile;
    $downloadsBefore = $rs->downloads;
    put($command, 'oaiPmhEndpoints', ['FOMU' => new OfflineArchive(['old' => $legacyMd5, 'current' => $md5])]);
    $links = "https://offline.invalid/old\n\nhttps://offline.invalid/current";
    check(call($command, 'getManualReplacementSafetyError', 87573, '87573.tif', $links, 'FOMU') === null
        && $rs->downloads === $downloadsBefore + 1, 'Multiple linked archive versions should require only one original download.');
    $otherMd5 = str_repeat('d', 32);
    call($command, 'storeUploadedChecksum', $otherMd5, 9999);
    foreach ([new OfflineArchive($legacyMd5), new OfflineArchive($otherMd5), new OfflineArchive(str_repeat('e', 32)),
        new OfflineArchive('invalid'), new OfflineArchive(''), new OfflineArchive($md5, 'in_progress'),
        new OfflineArchive($md5, 'completed', 9999)] as $archive) {
        put($command, 'oaiPmhEndpoints', ['FOMU' => $archive]);
        check(call($command, 'getManualReplacementSafetyError', 87573, '87573.tif', $assetUrl, 'FOMU') !== null,
            'A different file, unverifiable checksum, unfinished archive or another resource must block manual replacement.');
    }
    $em->getConnection()->update('file_checksums', ['file_state' => FileChecksum::REPLACEMENT], ['file_checksum' => $md5]);
    put($command, 'oaiPmhEndpoints', ['FOMU' => new OfflineArchive($md5)]);
    check(call($command, 'getManualReplacementSafetyError', 87573, '87573.tif', $assetUrl, 'FOMU') !== null,
        'A local preview checksum cannot serve as proof of an archived original.');
    echo "PASS: manual deletion requires the current original and a completed archive for the same resource\n";

    $em = $newDatabase();
    $db = $em->getConnection();
    $rs = new OfflineResourceSpace();
    $ftp = new OfflineFtp($db, [true, true]);
    $rest = new OfflineRest();
    $cmd = command($em, $rs, $ftp);
    put($cmd, 'restApi', $rest);
    put($cmd, 'outputFolder', $directory);
    $twig = new Twig\Environment(new Twig\Loader\ArrayLoader([
        'fixture' => '<metadata><credit>{{ resource.credit }}</credit><md5>{{ md5_hash }}</md5></metadata>',
    ]));
    put($cmd, 'metadataTemplate', $twig->load('fixture'));
    $schema = $directory . '/fixture.xsd';
    file_put_contents($schema, '<xs:schema xmlns:xs="http://www.w3.org/2001/XMLSchema"><xs:element name="metadata">'
        . '<xs:complexType><xs:sequence><xs:any minOccurs="1" maxOccurs="unbounded" processContents="skip"/>'
        . '</xs:sequence></xs:complexType></xs:element></xs:schema>');
    put($cmd, 'templateXsdSchemaFile', $schema);
    $rs->localOriginal = $directory . '/source.tif';
    $tiff = new Imagick();
    $tiff->newImage(2, 2, new ImagickPixel('rgb(12,46,163)'), 'TIFF');
    $tiff->setImageDepth(8);
    $tiff->writeImage($rs->localOriginal);
    $deliveredMd5 = md5_file($rs->localOriginal);
    $imageMd5 = TiffImageChecksum::calculate($rs->localOriginal);
    $data = ['status' => 'offload_but_keep_original', 'originalfilename' => 'photo.tif', 'description' => 'Offline photo', 'credit' => 'First credit'];
    $process = static function (array $meta, bool $file) use ($cmd): void {
        call($cmd, 'processResource', 87573, [], $meta, 'FOMU', 'tif', $file, '');
    };
    $rs->failedField = 'status';
    $process($data, true);
    check(count($ftp->transfers) === 2 && $db->fetchOne('SELECT tiff_image_md5_v1 FROM file_checksums') === $imageMd5,
        'A successful image and XML transfer must register the TIFF fingerprint even if the RS status write fails.');
    $rs->failedField = null;
    $tiff->setImageProperty('comment', 'Different credit in the exported TIFF');
    $tiff->writeImage($rs->localOriginal);
    $repackedMd5 = md5_file($rs->localOriginal);
    check($repackedMd5 !== $deliveredMd5, 'The fixture must model different file bytes.');
    check(call($cmd, 'restorePendingIfDelivered', 87573, array_replace($data, $rs->fields))
        && $rs->fields['status'] === 'offload_pending_but_keep_original' && count($ftp->transfers) === 2,
        'A retry after a failed RS write must recover the same delivery without sending again.');
    $sentAt = $rs->fields['file_time'];
    $db->executeStatement('UPDATE file_checksums SET file_state = NULL');
    $oldData = array_replace($data, $rs->fields, ['status' => 'offload_failed_but_keep_original',
        'error' => '2026-09-01 13:00:00 - No meemoo record was found within 720 hours after offload.']);
    check(call($cmd, 'restorePendingIfDelivered', 87573, $oldData)
        && $rs->fields['file_time'] === $sentAt && $db->fetchOne('SELECT file_state FROM file_checksums') === FileChecksum::VERIFY_PENDING,
        'A provable legacy timeout must recover the intended delivery with its original date.');
    $db->executeStatement('UPDATE file_checksums SET file_state = NULL, tiff_image_md5_v1 = NULL');
    check(call($cmd, 'findMatchingTiffUploads', 87573, $repackedMd5, $imageMd5, false) === [],
        'Unknown legacy image content must never be inferred from a different byte stream.');
    check(call($cmd, 'findMatchingTiffUploads', 87573, $deliveredMd5, $imageMd5, true) === [$deliveredMd5]
        && $db->fetchOne('SELECT tiff_image_md5_v1 FROM file_checksums') === $imageMd5,
        'A legacy fingerprint may be recovered from the exact original bytes.');
    check(call($cmd, 'findMatchingTiffUploads', 88888, $repackedMd5, $imageMd5, false) === [],
        'Image matches are scoped to the same ResourceSpace resource.');

    $otherVersion = str_repeat('1', 32);
    call($cmd, 'storeUploadedChecksum', $otherVersion, 87573);
    put($cmd, 'oaiPmhEndpoints', ['FOMU' => new OfflineArchive(['target' => $deliveredMd5, 'other' => $otherVersion])]);
    $linked = array_replace($data, $rs->fields, ['status' => 'offloaded_but_keep_original', 'credit' => 'New credit',
        'asset' => "https://offline.invalid/target\n\nhttps://offline.invalid/other"]);
    $process($linked, true);
    check(count($ftp->transfers) === 2 && array_keys($rest->updates) === ['target']
        && $rest->updates['target']['Metadata']['Dynamic'] === ['credit' => 'New credit'],
        'Different credits must update only the matching archive asset without another FTP delivery.');
    check($db->fetchOne('SELECT resource_id FROM file_checksums WHERE file_checksum = ?', [$repackedMd5]) === false,
        'The repacked file that was never sent must not become archive evidence.');
    $rest->updates = [];
    $process(array_replace($linked, ['error' => 'Previous request failed.']), false);
    check(array_keys($rest->updates) === ['target'], 'A metadata-only retry must target the same delivery.');
    $db->executeStatement('UPDATE file_checksums SET file_state = ? WHERE file_checksum = ?', [FileChecksum::ARCHIVED, $deliveredMd5]);
    $previewMd5 = md5('local JPEG replacement');
    $db->insert('file_checksums', ['resource_id' => 87573, 'file_checksum' => $previewMd5, 'file_state' => FileChecksum::REPLACEMENT]);
    $preview = array_replace($linked, ['originalfilename' => '87573hpr_photo.jpg', 'md5checksum' => $previewMd5, 'error' => 'Retry']);
    $rest->updates = [];
    $process($preview, false);
    check(array_keys($rest->updates) === ['target'], 'Metadata on a local replacement must target the last archived delivery.');
    $rs->fields['md5checksum'] = $previewMd5;
    call($cmd, 'setDeliveryPending', 87573, $preview, time(), $deliveredMd5);
    check($rs->fields['md5checksum'] === $previewMd5, 'Recovering a pending receipt must preserve the verified replacement checksum.');
    $reader = (new ReflectionClass(ProcessOffloadedResourcesCommand::class))->newInstanceWithoutConstructor();
    put($reader, 'entityManager', $em);
    check(call($reader, 'loadKnownOffloadChecksums'), 'Could not load delivery history.');
    $history = (new ReflectionProperty($reader, 'knownOffloadChecksumsByResource'))->getValue($reader);
    check(!isset($history[87573][$previewMd5]), 'A local replacement must never be accepted as a delivered archive file.');
    put($cmd, 'lastOffloadTimestamp', strtotime('2026-10-01 UTC'));
    $rs->metadataChangedAt = '2026-09-15 12:00:00';
    check(call($cmd, 'shouldOffloadMetadata', 87573, ['modified' => '2026-10-02'], ['metadata_time' => '2026-09-01T00:00:00Z'], false),
        'Credit edits during Pending must be synchronized after finalization even after the global cursor advances.');
    $tiff->importImagePixels(0, 0, 1, 1, 'RGB', Imagick::PIXEL_CHAR, [13, 46, 163]);
    $tiff->writeImage($rs->localOriginal);
    $newFtp = new OfflineFtp($db, [true, true], 3);
    put($cmd, 'ftpUtil', $newFtp);
    $process($linked, true);
    check(count($newFtp->transfers) === 2 && $rs->fields['status'] === 'offload_pending_but_keep_original'
        && $rs->fields['md5checksum'] === md5_file($rs->localOriginal), 'A genuinely changed TIFF must be delivered as a new version.');
    $db->executeStatement('UPDATE file_checksums SET file_state = ? WHERE file_state = ?', [FileChecksum::ARCHIVED, FileChecksum::PENDING]);
    $tiff->setImageDepth(32);
    $tiff->setOption('quantum:format', 'floating-point');
    $tiff->writeImage($rs->localOriginal);
    $floatFtp = new OfflineFtp($db, [true, true], 4);
    put($cmd, 'ftpUtil', $floatFtp);
    ob_start();
    $process($linked, true);
    $log = ob_get_clean();
    $float = $db->fetchAssociative('SELECT file_state, tiff_image_md5_v1 FROM file_checksums WHERE file_checksum = ?', [md5_file($rs->localOriginal)]);
    check(count($floatFtp->transfers) === 2 && str_contains($log, 'using file MD5 only')
        && $float['file_state'] === FileChecksum::PENDING && $float['tiff_image_md5_v1'] === null,
        'A floating-point TIFF must still be uploaded, with full-file verification and no lossy image fingerprint.');
    echo "PASS: real TIFF upload, failed status recovery, historical backfill, scoped metadata-only update and new image delivery\n";

    $firstScan = $directory . '/first.tif';
    $secondScan = $directory . '/second.tif';
    $newCredit = $directory . '/new-credit.tif';
    $image = new Imagick();
    $image->newImage(2, 2, new ImagickPixel('red'), 'TIFF');
    $image->setImageDepth(8);
    $image->writeImage($firstScan);
    $image->setImageProperty('comment', 'New credit');
    $image->writeImage($newCredit);
    $image->importImagePixels(0, 0, 1, 1, 'RGB', Imagick::PIXEL_CHAR, [10, 20, 30]);
    $image->writeImage($secondScan);
    $firstMd5 = md5_file($firstScan);
    $secondMd5 = md5_file($secondScan);
    $fileTime = strtotime('2026-08-01T10:00:00Z');

    $previewPath = $directory . '/preview.jpg';
    $image->writeImage('JPEG:' . $previewPath);
    $localRs = new class($previewPath) extends ResourceSpace {
        public function __construct(private string $preview)
        {
            parent::__construct(new ParameterBag([
                'resourcespace_api' => ['url' => 'data://text/plain,offline', 'username' => 'fixture', 'key' => 'fixture'],
                'replacement_image_types' => ['hpr'], 'all_image_types' => ['hpr'],
                'tmp_download_folder_path' => dirname($preview) . '/', 'tmp_download_folder_url' => 'file:///local-fixture',
            ]));
        }
        public function getResourcePath($id, $type, $filePath, $extension = ''): mixed { return $this->preview; }
    };
    $preparedPreview = $directory . '/87573hpr_photo.jpg';
    $blocked = $localRs->replaceOriginal(87573, 'photo.tif', $em, static function () use ($preparedPreview): string {
        check(is_file($preparedPreview), 'The preview must be ready before checking the current original.');
        return 'Keep original.';
    });
    check($blocked === ['status' => false, 'message' => 'Keep original.'] && !is_file($preparedPreview),
        'The real replacement must honour the last check and clean up its temporary preview.');

    foreach (['changed while pending', 'old failure recovered first', 'late confirmation while failed', 'queue status write retried',
        'previous upload of second scan', 'credit edit', 'unknown image checksum', 'unreadable original', 'manual deletion'] as $scenario) {
        $em = $newDatabase();
        $db = $em->getConnection();
        $rs = new OfflineResourceSpace();
        $keep = in_array($scenario, ['old failure recovered first', 'manual deletion'], true);
        $suffix = $keep ? '_but_keep_original' : '';
        $rs->fields = ['status' => 'offload' . $suffix, 'originalfilename' => '87573hpr_scan.tif',
            'description' => 'Offline photo', 'credit' => 'Photographer'];
        $rs->localOriginal = $firstScan;
        $rs->fileModified = $fileTime;
        $ftp = new OfflineFtp($db, [true, true]);
        $cmd = command($em, $rs, $ftp);
        put($cmd, 'outputFolder', $directory);
        put($cmd, 'metadataTemplate', $twig->load('fixture'));
        put($cmd, 'templateXsdSchemaFile', $schema);
        foreach ([
            'resourceIdFilter' => null, 'collectionKey' => 'publisher', 'collections' => ['values' => ['FOMU']],
            'offloadStatusFilter' => ['offload', 'offload_but_keep_original', 'offloaded', 'offloaded_but_keep_original',
                'offload_failed', 'offload_failed_but_keep_original', 'offloaded_now_delete_original'],
            'mandatoryResourceSpaceFields' => ['description'], 'forbiddenResourceSpaceFields' => [], 'offloadErrorFieldRef' => 148,
            'lastTimestampFile' => $directory . '/cursor', 'lastOffloadTimestamp' => time(),
        ] as $property => $value) {
            put($cmd, $property, $value);
        }
        call($cmd, 'processCollections');
        check($rs->fields['md5checksum'] === $firstMd5 && $rs->fields['status'] === 'offload_pending' . $suffix
            && (int) $db->fetchOne('SELECT source_file_modified FROM file_checksums') === $fileTime,
            'The first real upload must record the source file version.');
        if ($scenario === 'manual deletion') {
            confirm($em, $rs, $firstMd5);
            check($rs->fields['status'] === 'offloaded_but_keep_original' && $rs->replacements === [], 'Keep the first archived scan locally.');
            $rs->fields['status'] = 'offloaded_now_delete_original';
            $rs->localOriginal = $secondScan; // Same filename, timestamp and stored MD5 as the archived scan.
            put($cmd, 'deleteOriginals', true);
            put($cmd, 'oaiPmhEndpoints', ['FOMU' => new OfflineArchive($firstMd5)]);
            call($cmd, 'processCollections');
            check($rs->replacements === [] && $rs->fields['status'] === 'offloaded_now_delete_original'
                && $rs->fields['originalfilename'] === '87573hpr_scan.tif' && !empty($rs->fields['error']) && count($ftp->transfers) === 2,
                'Manually choosing delete must preserve the newer full-resolution scan and explain why it was kept.');
            $rs->localOriginal = $firstScan;
            $rs->afterDownload = static function () use ($rs, $secondScan): void {
                $rs->localOriginal = $secondScan;
                $rs->fileModified++;
            };
            call($cmd, 'processCollections');
            check($rs->replacements === [] && str_contains($rs->fields['error'], 'during verification'),
                'Changing the original during verification must stop the replacement.');
            $rs->afterDownload = null;
            $rs->localOriginal = $newCredit;
            call($cmd, 'processCollections');
            check($rs->replacements === [md5_file($newCredit)] && $rs->fields['status'] === 'offloaded' && $rs->fields['error'] === '',
                'Manual deletion may finish when only the embedded credit differs from the archived TIFF.');
            echo "PASS: manual status protects an unarchived scan and accepts a metadata-only change\n";
            continue;
        }
        $rs->fileModified++; // Both file timestamps predate the end of the simulated FTP transfer.
        $rs->localOriginal = $scenario === 'credit edit' ? $newCredit : $secondScan;
        $alreadyUploaded = $scenario === 'previous upload of second scan';
        if ($alreadyUploaded) {
            $db->insert('file_checksums', ['resource_id' => 87573, 'file_checksum' => $secondMd5]);
        }
        if ($scenario === 'old failure recovered first' || $scenario === 'late confirmation while failed') {
            $db->executeStatement('UPDATE file_checksums SET file_state = NULL, source_file_modified = NULL, uploaded_at = NULL');
            $rs->fields['status'] = 'offload_failed' . $suffix;
            $rs->fields['error'] = 'No meemoo record was found within 720 hours after offload.';
            if ($scenario === 'old failure recovered first') {
                $rs->fileModified = $fileTime;
                call($cmd, 'processCollections');
                check($rs->fields['status'] === 'offload_pending' . $suffix && count($ftp->transfers) === 2,
                    'Recovering the old Failed status must wait for its confirmation and retain the new original.');
            }
        }
        if ($scenario === 'unknown image checksum' || $scenario === 'unreadable original') {
            if ($scenario === 'unknown image checksum') {
                $db->executeStatement('UPDATE file_checksums SET tiff_image_md5_v1 = NULL');
            } else {
                $rs->localOriginal = null;
                $rs->fileModified = null;
            }
            ob_start();
            confirm($em, $rs, $firstMd5);
            $rs->fileModified = $fileTime; // A retry must still verify the bytes.
            confirm($em, $rs, $firstMd5);
            $log = ob_get_clean();
            check($rs->replacements === [] && $rs->fields['status'] === 'offload_pending'
                && $rs->normalizeErrorMessage($rs->fields['error']) === ResourceSpace::ORIGINAL_UNVERIFIED
                && substr_count($log, ResourceSpace::ORIGINAL_UNVERIFIED) === 1,
                'An inconclusive comparison must keep the original and issue one warning across retries.');
            $rs->localOriginal = $firstScan;
            confirm($em, $rs, $firstMd5);
            check($rs->replacements === [$firstMd5] && $rs->fields['status'] === 'offloaded' && $rs->fields['error'] === '',
                'A later exact file match must resolve the warning and finish normally.');
        } elseif ($scenario === 'credit edit') {
            confirm($em, $rs, $firstMd5);
            check(md5_file($newCredit) !== $firstMd5 && $rs->replacements === [md5_file($newCredit)]
                && $rs->fields['status'] === 'offloaded' && count($ftp->transfers) === 2,
                'Embedded credit edits alone must allow normal completion of the initial upload.');
        } else {
            if ($scenario === 'queue status write retried') {
                $rs->failedField = 'status';
                confirm($em, $rs, $firstMd5);
                check($rs->replacements === [] && $rs->fields['status'] === 'offload_pending'
                    && $db->fetchOne('SELECT file_state FROM file_checksums') === FileChecksum::VERIFY_PENDING,
                    'A failed status write must leave the new original protected on the next run.');
                $rs->failedField = null;
            }
            confirm($em, $rs, $firstMd5);
            confirm($em, $rs, $firstMd5);
            check($rs->replacements === [] && $rs->fields['originalfilename'] === '87573hpr_scan.tif'
                && $rs->fields['status'] === 'offload' . $suffix
                && str_contains($rs->fields['asset'], $firstMd5)
                && $db->fetchOne('SELECT file_state FROM file_checksums WHERE file_checksum = ?', [$firstMd5]) === FileChecksum::NEW_ORIGINAL,
                'Confirming or replaying the old scan must leave the new original ready for upload.');
            $secondFtp = new OfflineFtp($db, [true, true], 1);
            put($cmd, 'ftpUtil', $secondFtp);
            call($cmd, 'processCollections');
            confirm($em, $rs, $firstMd5);
            check(count($secondFtp->transfers) === ($alreadyUploaded ? 0 : 2) && $rs->fields['md5checksum'] === $secondMd5
                && $rs->fields['status'] === 'offload_pending' . $suffix && $rs->replacements === [],
                'The normal uploader must send or reuse the new scan. An old callback cannot finalize it.');
            $downloads = $rs->downloads;
            confirm($em, $rs, $secondMd5);
            check($rs->fields['status'] === 'offloaded' . $suffix && $rs->replacements === ($keep ? [] : [$secondMd5])
                && $rs->downloads === $downloads + ($alreadyUploaded ? 1 : 0)
                && (int) $db->fetchOne("SELECT COUNT(*) FROM file_checksums WHERE file_state = 'archived'") === 2,
                'Only confirmation of the new scan may finish its offload, respecting the original keep/delete choice.');
        }
        echo 'PASS: ' . $scenario . PHP_EOL;
    }
} finally {
    foreach ($connections as $connection) {
        $connection->close();
    }
    $resolvedDirectory = realpath($directory);
    check($resolvedDirectory !== false && dirname($resolvedDirectory) === realpath(sys_get_temp_dir())
        && str_starts_with(basename($resolvedDirectory), 'offload-upload-'),
        'Cleanup must stay inside the uniquely created local test directory.');
    foreach (glob($directory . '/*') as $path) {
        unlink($path);
    }
    rmdir($directory);
}

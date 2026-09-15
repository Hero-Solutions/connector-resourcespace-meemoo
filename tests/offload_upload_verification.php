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
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Phpoaipmh\Endpoint;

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

final class OfflineResourceSpace extends ResourceSpace
{
    public array $fields = [];

    public function __construct() {}
    public function updateField($id, $field, $value, $nodeValue = false, $prependTimestamp = false): mixed
    {
        $this->fields[$field] = $value;
        return true;
    }
    public function updateFieldVerified($id, $field, $value, $attempts = 3): bool
    {
        return $this->updateField($id, $field, $value);
    }
    public function updateError($id, $field, $value, $resourceMetadata, $nodeValue = false, $prependTimestamp = false): mixed
    {
        return $this->updateField($id, $field, $value);
    }
    public function getOriginalFileMd5($id, string $extension, bool $requireValidImage = false): ?string
    {
        throw new LogicException('Manual completion must not download the current original for comparison.');
    }
}

final class OfflineFtp extends FtpUtil
{
    public array $transfers = [];

    public function __construct(private Connection $connection, private array $results) {}
    public function uploadFile($collection, $localFilename, $remoteFilename): bool
    {
        check((int) $this->connection->fetchOne('SELECT COUNT(*) FROM file_checksums') === 0,
            'An upload must not be recorded before both file transfers succeed.');
        $this->transfers[] = $remoteFilename;
        return array_shift($this->results) ?? false;
    }
}

final class OfflineArchive extends Endpoint
{
    public function __construct(private string $md5) {}
    public function getRecord($identifier, $metadataPrefix)
    {
        return simplexml_load_string('<OAI-PMH xmlns:mh="urn:fixture"><GetRecord><record><metadata>'
            . '<mh:asset xmlns:mh="urn:fixture"><fragment>fixture</fragment><data>'
            . ($this->md5 === '' ? '' : '<md5>' . $this->md5 . '</md5>')
            . '<title>Fixture</title><description>Offline fixture</description></data></mh:asset>'
            . '</metadata></record></GetRecord></OAI-PMH>');
    }
}

function command(EntityManager $entityManager, OfflineResourceSpace $rs, OfflineFtp $ftp): OffloadResourcesCommand
{
    $command = (new ReflectionClass(OffloadResourcesCommand::class))->newInstanceWithoutConstructor();
    $statuses = ['offload', 'offloaded', 'offload_failed', 'offload_pending', 'offload_but_keep_original',
        'offload_failed_but_keep_original', 'offloaded_but_keep_original', 'offload_pending_but_keep_original'];
    foreach ([
        'entityManager' => $entityManager, 'resourceSpace' => $rs, 'ftpUtil' => $ftp,
        'dryRun' => false, 'errorField' => 'error',
        'supportedExtensions' => ['jpg', 'jpeg', 'tif', 'tiff', 'jp2'],
        'offloadStatusField' => ['key' => 'status', 'values' => array_combine($statuses, $statuses)],
        'resourceSpaceMetadataFields' => ['offload_timestamp_resource' => 'file_time', 'offload_timestamp_metadata' => 'metadata_time'],
        'oaiPmhApi' => ['url' => 'https://offline.invalid/oai', 'metadata_prefix' => 'fixture', 'namespace' => 'mh',
            'fragment_id_xpath' => '//fragment', 'resource_data_xpath' => '//data'],
    ] as $property => $value) {
        put($command, $property, $value);
    }
    return $command;
}

$directory = sys_get_temp_dir() . '/offload-upload-' . bin2hex(random_bytes(8));
mkdir($directory);
$connections = [];
try {
    $imageFile = $directory . '/fixture.tif';
    // Opaque local bytes deliberately require no image decoder at this upload boundary.
    file_put_contents($imageFile, "II\x2b\x00\x08\x00\x00\x00fake-upload-payload");
    $md5 = md5_file($imageFile);

    $newDatabase = static function () use ($directory, &$connections): EntityManager {
        $connection = DriverManager::getConnection(['driver' => 'sqlite3', 'path' => $directory . '/' . count($connections) . '.sqlite']);
        $connections[] = $connection;
        $connection->executeStatement('CREATE TABLE file_checksums (file_checksum CHAR(32) PRIMARY KEY, resource_id INTEGER NOT NULL)');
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
        'successful upload needs no image decoder or database migration' => [$imageFile, $md5, [true, true], true, 2],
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
                new DOMDocument(), $xmlFile, true, $localFile, '87573.tif', '87573', 'FOMU');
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

    foreach ([$md5, $legacyMd5] as $archivedMd5) {
        put($command, 'oaiPmhEndpoints', ['FOMU' => new OfflineArchive($archivedMd5)]);
        check(call($command, 'getManualReplacementSafetyError', 87573, '87573.tif', 'https://offline.invalid/noid:asset', 'FOMU') === null,
            'Manual completion must accept a known upload without downloading the current original.');
    }
    $otherMd5 = str_repeat('d', 32);
    call($command, 'storeUploadedChecksum', $otherMd5, 9999);
    foreach ([$otherMd5, str_repeat('e', 32), 'invalid', ''] as $archivedMd5) {
        put($command, 'oaiPmhEndpoints', ['FOMU' => new OfflineArchive($archivedMd5)]);
        check(call($command, 'getManualReplacementSafetyError', 87573, '87573.tif', 'https://offline.invalid/noid:asset', 'FOMU') !== null,
            'Manual completion must reject missing, invalid, unknown or other-resource archive MD5s.');
    }
    echo "PASS: manual delete-after-offload requires a known resource ID and uploaded MD5\n";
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

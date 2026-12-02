<?php

declare(strict_types=1);

namespace App\Util {
    // This stand-in is loaded before Composer, so no HTTP client or live configuration is used.
    final class RestApi
    {
        public static array $requests = [];
        public static array $checks = [];

        public function __construct(\Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface $params) {}

        public function requestExportJob(string $publisher, string $id): array
        {
            [$expectedPublisher, $expectedId, $job] = array_shift(self::$requests) ?? throw new \RuntimeException('Unexpected export request.');
            if ($publisher !== $expectedPublisher || $id !== $expectedId) {
                throw new \RuntimeException('Unexpected export request.');
            }
            return ['success' => true, 'message' => json_encode([$job], JSON_THROW_ON_ERROR)];
        }

        public function checkExportJobStatus(string $publisher, string $jobId): array
        {
            [$expectedPublisher, $expectedJobId, $job] = array_shift(self::$checks) ?? throw new \RuntimeException('Unexpected export status check.');
            if ($publisher !== $expectedPublisher || $jobId !== $expectedJobId) {
                throw new \RuntimeException('Unexpected export status check.');
            }
            return ['success' => true, 'message' => json_encode($job, JSON_THROW_ON_ERROR)];
        }
    }
}

namespace {
    require dirname(__DIR__) . '/vendor/autoload.php';

    use App\Controller\DownloadController;
    use App\Util\RestApi;
    use Doctrine\DBAL\DriverManager;
    use Doctrine\ORM\EntityManager;
    use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
    use Doctrine\ORM\ORMSetup;
    use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

    function check(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    $db = DriverManager::getConnection(['driver' => 'sqlite3', 'memory' => true]);
    $db->executeStatement('CREATE TABLE exports (
        publisher VARCHAR(255) NOT NULL, id VARCHAR(255) NOT NULL, job_id VARCHAR(255) NOT NULL,
        status INTEGER NOT NULL DEFAULT 0, download_url VARCHAR(255), expires DATETIME
    )');
    $config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__) . '/src/Entity'], true);
    $config->setNamingStrategy(new UnderscoreNamingStrategy());
    $em = new EntityManager($db, $config);
    $controller = new DownloadController($em, new ParameterBag());

    $media = 'fixture-media';
    $db->insert('exports', ['publisher' => 'A', 'id' => $media, 'job_id' => 'old', 'status' => 1,
        'download_url' => '/expired', 'expires' => '2000-01-01 00:00:00']);
    $waiting = ['ExportJobId' => 'renewed', 'Status' => 'Waiting'];
    RestApi::$requests[] = ['A', $media, $waiting];
    $response = $controller->download('A', $media);
    check($response->getStatusCode() === 200 && str_contains($response->getContent(), 'requested'), 'Expected a pending download.');
    check((int) $db->fetchOne("SELECT status FROM exports WHERE job_id = 'old'") === 2, 'Old job should be expired.');
    check((int) $db->fetchOne("SELECT COUNT(*) FROM exports WHERE job_id = 'renewed' AND status = 0
        AND download_url IS NULL AND expires IS NULL") === 1, 'Expected one new pending job.');

    $em->clear();
    $complete = ['ExportJobId' => 'renewed', 'Status' => 'Completed', 'DownloadUrl' => '/fixture/ready.tif',
        'ExpiryDate' => '2099-01-01T00:00:00+00:00'];
    RestApi::$checks[] = ['A', 'renewed', $complete];
    check(str_contains($controller->download('A', $media)->getContent(), '/fixture/ready.tif'), 'Polling should return the ready link.');

    $db->insert('exports', ['publisher' => 'A', 'id' => $media, 'job_id' => 'also-pending', 'status' => 0]);
    $em->clear();
    check(str_contains($controller->download('A', $media)->getContent(), '/fixture/ready.tif'), 'A valid link should take priority over a pending job.');
    $db->update('exports', ['status' => 2], ['job_id' => 'also-pending']);

    // The same media and job IDs under another publisher must have their own state.
    $complete['DownloadUrl'] = '/fixture/other-publisher.tif';
    RestApi::$requests[] = ['B', $media, $complete];
    check(str_contains($controller->download('B', $media)->getContent(), '/fixture/other-publisher.tif'), 'Expected a separate immediately completed export.');

    // The export service can return a job ID already present in the history.
    $db->update('exports', ['status' => 2], ['publisher' => 'A', 'job_id' => 'renewed']);
    $em->clear();
    RestApi::$requests[] = ['A', $media, $waiting];
    check(str_contains($controller->download('A', $media)->getContent(), 'requested'), 'An existing job ID should be reusable.');
    $renewed = $db->fetchAllAssociative("SELECT status, download_url, expires FROM exports WHERE publisher = 'A' AND job_id = 'renewed'");
    check(count($renewed) === 1 && (int) $renewed[0]['status'] === 0 && $renewed[0]['download_url'] === null
        && $renewed[0]['expires'] === null, 'Reusing a job should reset its previous download link.');

    $em->clear();
    $stale = ['ExportJobId' => 'renewed', 'Status' => 'Completed', 'DownloadUrl' => '/expired',
        'ExpiryDate' => '2000-01-01T00:00:00+00:00'];
    RestApi::$checks[] = ['A', 'renewed', $stale];
    $complete['ExportJobId'] = 'latest';
    $complete['DownloadUrl'] = '/fixture/latest.tif';
    RestApi::$requests[] = ['A', $media, $complete];
    check(str_contains($controller->download('A', $media)->getContent(), '/fixture/latest.tif'), 'A job that expired before the next poll should be renewed.');
    check((int) $db->fetchOne("SELECT status FROM exports WHERE publisher = 'A' AND job_id = 'renewed'") === 2, 'Only the stale job should be expired.');
    check((int) $db->fetchOne("SELECT status FROM exports WHERE publisher = 'B' AND job_id = 'renewed'") === 1, 'The other publisher should keep its ready link.');

    $invalid = ['ExportJobId' => 'invalid', 'Status' => 'Completed', 'DownloadUrl' => '/fixture/invalid.tif', 'ExpiryDate' => 'invalid date'];
    RestApi::$requests[] = ['A', 'invalid-media', $invalid];
    check($controller->download('A', 'invalid-media')->getStatusCode() === 502, 'An invalid expiry should not produce a download link.');
    check((int) $db->fetchOne("SELECT COUNT(*) FROM exports WHERE id = 'invalid-media'") === 0, 'An invalid reply should not be cached.');
    check(RestApi::$requests === [] && RestApi::$checks === [], 'Some expected service calls were skipped.');
    echo "Download export renewal checks passed.\n";
}

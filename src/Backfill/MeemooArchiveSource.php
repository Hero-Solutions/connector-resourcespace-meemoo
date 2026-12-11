<?php

declare(strict_types=1);

namespace App\Backfill;

use App\ResourceSpace\ResourceSpace;
use App\Util\RestApi;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final class MeemooArchiveSource implements ArchiveSource
{
    public function __construct(
        private readonly RestApi $api,
        private readonly ResourceSpace $rs,
        private readonly string $statusField,
        private readonly string $temporary,
        private readonly ?string $caFile,
    ) {}

    public function job(string $collection, string $media, ?string $job): array
    {
        $response = $job === null
            ? $this->api->requestExportJob($collection, $media)
            : $this->api->checkExportJobStatus($collection, $job);
        if (!$response['success']) {
            preg_match('/^HTTP error (\d{3})\b/', (string) $response['message'], $m);
            $code = $m[1] ?? 'failed';
            if ($job !== null && in_array($code, ['404', '410'], true)) {
                return ['id' => $job, 'status' => 'Expired'];
            }
            if ($code === '401') {
                $this->api->forceRefreshAccessToken($collection);
            }
            throw new ArchiveFailure("export_$code");
        }
        return self::parseJob((string) $response['message'], $job);
    }

    public static function parseJob(string $body, ?string $expected): array
    {
        $data = json_decode($body, true);
        if ($expected === null && is_array($data) && array_is_list($data) && count($data) === 1) {
            $data = $data[0];
        }
        $id = $data['ExportJobId'] ?? null;
        if ((!is_string($id) && !is_int($id)) || trim((string) $id) === ''
            || ($expected !== null && (string) $id !== $expected)) {
            throw new ArchiveFailure('invalid_export_job');
        }
        $status = $data['Status'] ?? ($expected === null ? 'Waiting' : '');
        if (!is_string($status)) {
            throw new ArchiveFailure('invalid_export_status');
        }
        $expires = $data['ExpiryDate'] ?? null;
        if ($status === 'Completed' && is_string($expires) && ($time = strtotime($expires)) !== false && $time <= time()) {
            $status = 'Expired';
        }
        $details = [];
        foreach (['RecordId', 'FileName', 'OriginalFileName', 'FileSize', 'CreationDate', 'StartDate', 'EndDate', 'ExpiryDate'] as $field) {
            if (is_scalar($data[$field] ?? null)) {
                $details[$field] = ArchiveMetadata::text((string) $data[$field]);
            }
        }
        return ['id' => (string) $id, 'status' => $status, 'url' => $data['DownloadUrl'] ?? null, 'details' => $details];
    }

    public function original(int $id, array $snapshot): array
    {
        $this->verifyOriginal($id, $snapshot);
        $extension = strtolower(pathinfo($snapshot['filename'], PATHINFO_EXTENSION));
        $url = @$this->rs->getResourceUrl($id, $extension);
        if (!is_string($url)) {
            throw new ArchiveFailure('rs_download_unavailable');
        }
        $measurement = $this->download($url);
        $this->verifyOriginal($id, $snapshot);
        $expected = match ($extension) {
            'tif', 'tiff' => 'tiff',
            'jpg', 'jpeg' => 'jpeg',
            default => 'other',
        };
        if ($measurement['kind'] !== $expected) {
            throw new ArchiveFailure('rs_unexpected_file_type');
        }
        return $measurement;
    }

    public function current(int $id): array
    {
        $fields = $this->fields($id);
        return ['status' => $fields[$this->statusField] ?? null, 'filename' => $fields['originalfilename'] ?? null,
            'md5' => $fields['md5checksum'] ?? null];
    }

    public function links(int $id, string $field): string
    {
        return (string) ($this->fields($id)[$field] ?? '');
    }

    private function fields(int $id): array
    {
        $raw = @$this->rs->getRawResourceFieldData($id, $failed);
        if ($failed || !$raw) {
            throw new ArchiveFailure('rs_fields_unavailable');
        }
        return $this->rs->getResourceFieldDataAsAssocArray($raw);
    }

    private function verifyOriginal(int $id, array $snapshot): void
    {
        $fields = $this->current($id);
        if ($fields['status'] !== $snapshot['status'] || $fields['filename'] !== $snapshot['filename']
            || $fields['md5'] !== $snapshot['md5']
            || $this->rs->isReplacementFilename($id, $snapshot['filename'])) {
            throw new ArchiveFailure('rs_snapshot_changed');
        }
    }

    public function download(string $url): array
    {
        if (strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https') {
            throw new ArchiveFailure('invalid_download_url');
        }
        $file = ArchiveJournal::open($this->temporary, 'wb');
        try {
            $curl = curl_init($url);
            $headers = [];
            $options = [
                CURLOPT_FILE => $file, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5,
                CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$headers): int {
                    if (str_starts_with($line, 'HTTP/')) {
                        $headers = [];
                    } elseif (str_contains($line, ':')) {
                        [$name, $value] = explode(':', $line, 2);
                        $name = strtolower($name);
                        if (in_array($name, ['content-type', 'content-length', 'content-disposition', 'last-modified', 'etag'], true)) {
                            $headers[$name] = ArchiveMetadata::text($value);
                        }
                    }
                    return strlen($line);
                },
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_CONNECTTIMEOUT => 20, CURLOPT_LOW_SPEED_LIMIT => 1024, CURLOPT_LOW_SPEED_TIME => 120,
                CURLOPT_TIMEOUT => 7200, CURLOPT_FAILONERROR => true,
            ];
            if ($this->caFile !== null) {
                $options[CURLOPT_CAINFO] = $this->caFile;
            }
            if (!curl_setopt_array($curl, $options)) {
                throw new ArchiveFailure('download_setup_failed');
            }
            $ok = curl_exec($curl);
            $code = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            $size = curl_getinfo($curl, CURLINFO_CONTENT_LENGTH_DOWNLOAD_T);
            unset($curl);
            if (!$ok || $code !== 200 || !fflush($file)) {
                throw new ArchiveFailure("download_http_$code");
            }
            fclose($file);
            clearstatcache(true, $this->temporary);
            $bytes = filesize($this->temporary);
            if (!$bytes || ($size >= 0 && $size !== $bytes)) {
                throw new ArchiveFailure('incomplete_download');
            }
            $result = json_decode(self::worker($this->temporary), true);
            if (!is_array($result) || !preg_match('/^[a-f0-9]{32}$/D', $result['md5'] ?? '')
                || ($result['bytes'] ?? null) !== $bytes || !array_key_exists('image', $result)
                || !in_array($result['kind'] ?? null, ['tiff', 'jpeg', 'other'], true)
                || ($result['image'] !== null && !preg_match($result['kind'] === 'tiff' ? '/^[a-f0-9]{32}$/D' : '/^[a-f0-9]{64}$/D', $result['image']))) {
                throw new ArchiveFailure('invalid_decoder_result');
            }
            return $result + ['response_headers' => $headers];
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
            if (!unlink($this->temporary)) {
                throw new \RuntimeException('Cannot remove temporary image.');
            }
        }
    }

    public static function checkWorker(): void
    {
        if (self::worker('--check') !== 'ready') {
            throw new ArchiveFailure('decoder_unavailable');
        }
    }

    private static function worker(string $argument): string
    {
        $cmd = [PHP_BINARY, '-d', 'display_errors=stderr', dirname(__DIR__, 2) . '/bin/measure-archive-image.php', $argument];
        // Decoder warnings must never become part of the JSON result.
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $process = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $null, 'a']], $pipes);
        if (!is_resource($process)) {
            throw new ArchiveFailure('decoder_start_failed');
        }
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        if (proc_close($process) !== 0 || $output === false) {
            throw new ArchiveFailure('decoder_failed_check_ffi_imagick_libtiff');
        }
        return trim($output);
    }
}

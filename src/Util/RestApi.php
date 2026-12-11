<?php

namespace App\Util;

use DateTimeImmutable;
use DateTimeInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

class RestApi
{
    private string $authUrl;
    private string $metadataEditUrl;
    private string $exportUrl;
    private array $credentials;

    private bool $overrideCertificateAuthorityFile;
    private string $sslCertificateAuthorityFile;

    private array $tokens = [];
    private array $tokenExpiresAt = [];

    public function __construct(ParameterBagInterface $params, private readonly ?int $timeoutSeconds = null)
    {
        $restApi = $params->get('rest_api');
        $this->authUrl = $restApi['auth_url'];
        $this->metadataEditUrl = $restApi['metadata_edit_url'];
        $this->exportUrl = $restApi['export_url'];
        $this->credentials = $restApi['credentials'];

        $this->overrideCertificateAuthorityFile = $params->get('override_certificate_authority');
        $this->sslCertificateAuthorityFile = $params->get('ssl_certificate_authority_file');
    }

    public function getRawAccessToken(string $collection): ?string
    {
        $this->ensureValidAccessToken($collection);

        if (!array_key_exists($collection, $this->tokens)) {
            echo 'No valid OAuth token generated!' . PHP_EOL;
            return null;
        }

        return $this->tokens[$collection];
    }

    public function getAccessToken(string $collection): ?string
    {
        $token = $this->getRawAccessToken($collection);

        return $token !== null ? urlencode($token) : null;
    }

    public function ensureValidAccessToken(string $collection, int $refreshBeforeSeconds = 600): bool
    {
        if (!array_key_exists($collection, $this->tokens) || !array_key_exists($collection, $this->tokenExpiresAt)) {
            $this->initializeToken($collection);
            return array_key_exists($collection, $this->tokens);
        }

        $expiresAt = $this->tokenExpiresAt[$collection];
        if (!$expiresAt instanceof DateTimeInterface) {
            $this->initializeToken($collection);
            return array_key_exists($collection, $this->tokens);
        }

        if ($expiresAt->getTimestamp() <= time() + $refreshBeforeSeconds) {
            $this->initializeToken($collection);
            return array_key_exists($collection, $this->tokens);
        }

        return true;
    }

    public function forceRefreshAccessToken(string $collection): bool
    {
        unset($this->tokens[$collection], $this->tokenExpiresAt[$collection]);

        $this->initializeToken($collection);

        return array_key_exists($collection, $this->tokens);
    }

    public function updateMetadata($collection, $fragmentId, $jsonQuery): bool
    {
        $accessToken = $this->getAccessToken($collection);
        if($accessToken === null) {
            echo 'No valid OAuth token - metadata was not updated!' . PHP_EOL;
            return false;
        }

        // Remove zero width spaces (no idea how they got there)
        $jsonQuery = str_replace( '\u200b', '', $jsonQuery);

        $ch = curl_init();
        if ($this->overrideCertificateAuthorityFile) {
            curl_setopt($ch,CURLOPT_CAINFO, $this->sslCertificateAuthorityFile);
            curl_setopt($ch,CURLOPT_CAPATH, $this->sslCertificateAuthorityFile);
        }
        curl_setopt($ch,CURLOPT_URL, $this->metadataEditUrl . $fragmentId . '?access_token=' . $accessToken);
        curl_setopt($ch,CURLOPT_POST, true);
        curl_setopt($ch,CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array('Content-Type: application/json'));
        curl_setopt($ch,CURLOPT_POSTFIELDS, $jsonQuery);

        $result = false;
        $resultJson = curl_exec($ch);
        if (!curl_errno($ch)) {
            switch ($http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE)) {
                case 200:  # OK
                    $result = true;
                    break;
                default:
                    echo 'HTTP error ' .  $http_code . ': ' . json_decode($resultJson)->Message . PHP_EOL;
                    break;
            }
        }
        return $result;
    }

    public function requestExportJob($collection, $id): array
    {
        $resultJson = 'ERROR';
        if (!$this->ensureValidAccessToken($collection)) {
            return array(
                "success" => false,
                "message" => 'No valid OAuth token - could not download original. Please report the following error to the museum\'s system administrator: ' . $resultJson
            );
        }

        $jsonQuery = json_encode(array("Records" => array(array("RecordId" => $id))));

        $ch = curl_init();
        $this->applyTimeout($ch);
        if ($this->overrideCertificateAuthorityFile) {
            curl_setopt($ch,CURLOPT_CAINFO, $this->sslCertificateAuthorityFile);
            curl_setopt($ch,CURLOPT_CAPATH, $this->sslCertificateAuthorityFile);
        }
        curl_setopt($ch,CURLOPT_URL, $this->exportUrl . '?access_token=' . urlencode($this->getAccessToken($collection)));
        curl_setopt($ch,CURLOPT_POST, true);
        curl_setopt($ch,CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array('Content-Type: application/json'));
        curl_setopt($ch,CURLOPT_POSTFIELDS, $jsonQuery);

        $resultJson = curl_exec($ch);
        $success = false;
        if (!curl_errno($ch)) {
            switch ($http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE)) {
                case 200:  # OK
                case 201:  # OK (created)
                    $success = true;
                    break;
                default:
                    return array(
                        "success" => false,
                        "message" => 'HTTP error ' .  $http_code . ': ' . $resultJson
                    );
                    break;
            }
        }
        return array(
            "success" => $success,
            "message" => $resultJson
        );
    }

    public function checkExportJobStatus($collection, $jobId): array
    {
        $resultJson = 'ERROR';
        if (!$this->ensureValidAccessToken($collection)) {
            return array(
                "success" => false,
                "message" => 'No valid OAuth token - could not download original. Please report the following error to the museum\'s system administrator: ' . $resultJson
            );
        }

        $ch = curl_init();
        $this->applyTimeout($ch);
        if ($this->overrideCertificateAuthorityFile) {
            curl_setopt($ch,CURLOPT_CAINFO, $this->sslCertificateAuthorityFile);
            curl_setopt($ch,CURLOPT_CAPATH, $this->sslCertificateAuthorityFile);
        }
        curl_setopt($ch,CURLOPT_URL, $this->exportUrl . urlencode($jobId) . '?access_token=' . urlencode($this->getAccessToken($collection)));
        curl_setopt($ch,CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array('Content-Type: application/json'));

        $resultJson = curl_exec($ch);
        $success = false;
        if (!curl_errno($ch)) {
            switch ($http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE)) {
                case 200:  # OK
                case 201:  # OK (created)
                    $success = true;
                    break;
                default:
                    return array(
                        "success" => false,
                        "message" => 'HTTP error ' .  $http_code . ': ' . $resultJson
                    );
                    break;
            }
        }
        return array(
            "success" => $success,
            "message" => $resultJson
        );
    }

    private function applyTimeout(\CurlHandle $ch): void
    {
        if ($this->timeoutSeconds !== null) {
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, min(15, $this->timeoutSeconds));
            curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeoutSeconds);
        }
    }

    private function initializeToken(string $collection): string|bool
    {
        $ch = curl_init();
        if ($ch === false) {
            return 'Failed to initialize cURL';
        }
        $this->applyTimeout($ch);

        if ($this->overrideCertificateAuthorityFile) {
            curl_setopt($ch,CURLOPT_CAINFO, $this->sslCertificateAuthorityFile);
            curl_setopt($ch,CURLOPT_CAPATH, $this->sslCertificateAuthorityFile);
        }

        curl_setopt($ch, CURLOPT_URL, $this->authUrl);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS,
            'username=' . urlencode($this->credentials[$collection]['username'])
            . '&password=' . urlencode($this->credentials[$collection]['password'])
            . '&client_id=' . urlencode($this->credentials[$collection]['client_id'])
            . '&client_secret=' . urlencode($this->credentials[$collection]['client_secret'])
        );

        $resultJson = curl_exec($ch);
        if ($resultJson === false) {
            $error = 'Error initializing token: ' . curl_error($ch) . ': ' . curl_errno($ch);
            echo $error . PHP_EOL;
            return $error;
        }

        if (!curl_errno($ch)) {
            $result = json_decode($resultJson);

            if (is_object($result) && property_exists($result, 'access_token')) {
                $this->tokens[$collection] = $result->access_token;

                $expiresIn = property_exists($result, 'expires_in') ? (int) $result->expires_in : 3600;
                $this->tokenExpiresAt[$collection] = new DateTimeImmutable('+' . max(1, $expiresIn) . ' seconds');

                return $resultJson;
            }

            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($httpCode === 200) {
                $resultJson = 'Error: ' . $resultJson;
            } else {
                $resultJson = 'HTTP error ' . $httpCode . ': ' . $resultJson;
            }
        }

        return $resultJson;
    }
}

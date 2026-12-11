<?php

declare(strict_types=1);

// A native decoder crash must not take the download queue with it. No kernel, network or configuration.
use App\Backfill\ArchiveMetadata;
use App\Util\TiffImageChecksum;

require dirname(__DIR__) . '/src/Backfill/ArchiveMetadata.php';
require dirname(__DIR__) . '/src/Util/TiffPixelReader.php';
require dirname(__DIR__) . '/src/Util/TiffImageChecksum.php';

try {
    TiffImageChecksum::checkRequirements();
    if (($argv[1] ?? '') === '--check') {
        echo 'ready';
        exit(0);
    }
    $path = realpath($argv[1]);
    if ($path === false || !is_file($path) || filesize($path) < 1) {
        exit(1);
    }
    $magic = file_get_contents($path, false, null, 0, 4);
    $kind = match (true) {
        in_array($magic, ["II*\0", "MM\0*", "II+\0", "MM\0+"], true) => 'tiff',
        str_starts_with($magic, "\xff\xd8\xff") => 'jpeg',
        default => 'other',
    };
    $file = fopen($path, 'rb');
    $md5Hash = hash_init('md5');
    $shaHash = hash_init('sha256');
    $bytes = 0;
    while (!feof($file)) {
        $chunk = fread($file, 1048576);
        if ($chunk === false || ($chunk === '' && !feof($file))) {
            exit(1);
        }
        $bytes += strlen($chunk);
        hash_update($md5Hash, $chunk);
        hash_update($shaHash, $chunk);
    }
    fclose($file);
    $result = [
        'md5' => hash_final($md5Hash), 'sha256' => hash_final($shaHash), 'bytes' => $bytes,
        'kind' => $kind, 'image' => null, 'measured_at' => gmdate('Y-m-d\TH:i:s\Z'),
        'decoder' => ['php' => PHP_VERSION, 'imagick' => phpversion('imagick'),
            'imagemagick' => Imagick::getVersion()['versionString']],
    ];
    try {
        if ($kind === 'tiff') {
            $result['algorithm'] = 'tiff_image_md5_v1';
            $result['pages'] = TiffImageChecksum::pages($path);
            $result['image'] = TiffImageChecksum::digest($result['pages']);
        } elseif ($kind === 'jpeg') {
            // JPEG is comparison-only. Never store its digest in the TIFF v1 column.
            Imagick::setResourceLimit(Imagick::RESOURCETYPE_MEMORY, 128 * 1024 * 1024);
            Imagick::setResourceLimit(Imagick::RESOURCETYPE_MAP, 128 * 1024 * 1024);
            $jpeg = new Imagick('JPEG:' . $path);
            $icc = $jpeg->getImageProfiles('icc')['icc'] ?? '';
            $result['algorithm'] = 'jpeg_image_sha256_v1';
            $result['pages'] = [[
                'width' => $jpeg->getImageWidth(), 'height' => $jpeg->getImageHeight(),
                'depth' => $jpeg->getImageDepth(), 'colorspace' => $jpeg->getImageColorspace(),
                'orientation' => $jpeg->getImageOrientation() ?: Imagick::ORIENTATION_TOPLEFT,
                'icc' => hash('sha256', $icc), 'pixels' => $jpeg->getImageSignature(),
            ]];
            $result['image'] = hash('sha256', json_encode(array_values($result['pages'][0]), JSON_THROW_ON_ERROR));
            $jpeg->clear();
        }
    } catch (Throwable $e) {
        $result['image_error'] = [$e::class, ArchiveMetadata::text(str_replace($path, '[file]', $e->getMessage()))];
    }
    if ($kind !== 'other') {
        try {
            $result['embedded'] = ArchiveMetadata::embedded($path, $kind);
        } catch (Throwable $e) {
            $result['metadata_error'] = $e::class;
        }
    }
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable) {
    exit(1);
}

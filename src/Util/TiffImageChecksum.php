<?php

namespace App\Util;

use Imagick;
use UnexpectedValueException;

final class TiffImageChecksum
{
    public static function checkRequirements(): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        if (!class_exists(Imagick::class) || Imagick::queryFormats('TIFF') === []) {
            throw new UnexpectedValueException('TIFF image comparison requires PHP CLI Imagick with TIFF support.');
        }
        TiffPixelReader::loadLibrary();
        $checked = true;
    }

    /**
     * Version 1. Only the decoded image and its interpretation belong here.
     * Descriptive TIFF, IPTC and XMP fields may change on every download.
     */
    public static function calculate(string $localFile): string
    {
        return self::digest(self::pages($localFile));
    }

    public static function digest(array $pages): string
    {
        return md5(json_encode($pages, JSON_THROW_ON_ERROR));
    }

    /** Exact ordered v1 inputs, including the per-page pixel SHA-256. No pixels are retained. */
    public static function pages(string $localFile): array
    {
        self::checkRequirements();
        $reader = TiffPixelReader::open($localFile);
        $pages = [];
        try {
            $headers = new Imagick();
            $headers->pingImage('TIFF:' . $localFile);
            $hasPage = true;
            foreach ($headers as $index => $page) {
                if (!$hasPage) {
                    throw new UnexpectedValueException('TIFF readers disagree on the page count.');
                }
                $pages[] = $reader->readPage(self::properties($page, false))
                    ?? self::readConvertedPage($localFile, $index, $page);
                $hasPage = $reader->nextPage();
            }
            if ($hasPage || $pages === []) {
                throw new UnexpectedValueException('Incomplete TIFF page list.');
            }
        } finally {
            $reader->close();
        }
        return $pages;
    }

    private static function properties(Imagick $page, bool $decoded): array
    {
        $depth = $page->getImageDepth();
        $maxDepth = Imagick::getQuantumDepth()['quantumDepthLong'];
        $sampleFormat = strtolower((string) $page->getImageProperty('quantum:format'));
        if ($depth < 1 || $depth > min(16, $maxDepth) || !in_array($sampleFormat, ['', 'unsigned'], true)) {
            throw new UnexpectedValueException('The decoder cannot reliably compare this TIFF sample precision.');
        }

        // Store names, not ImageMagick's version-dependent colorspace IDs.
        $colorspace = strtolower((string) $page->identifyFormat('%[colorspace]'));
        $orientation = strtolower((string) $page->identifyFormat('%[orientation]'));
        $channels = match ($colorspace) {
            'rgb', 'srgb' => 'RGB',
            'gray', 'lineargray' => 'R', // The red component is the stored gray value, without a luminance conversion.
            'cmyk' => 'CMYK',
            default => throw new UnexpectedValueException('Unsupported TIFF colorspace: ' . $colorspace),
        };
        if (!in_array($orientation, ['undefined', 'topleft', 'topright', 'bottomright', 'bottomleft',
            'lefttop', 'righttop', 'rightbottom', 'leftbottom'], true)) {
            throw new UnexpectedValueException('Unsupported TIFF orientation.');
        }
        // A pinged header need not report any channels. libtiff checks every sample on that path.
        if ($decoded) {
            if ($page->getImageAlphaChannel()) {
                $channels .= 'A';
            }
            $layout = trim((string) $page->identifyFormat('%[channels]'));
            if (!preg_match('/^(?:s?rgb|(?:linear)?gray|cmyk)a?(?:\s+(\d+)\.(\d+))?$/i', $layout, $counts)
                || (isset($counts[1]) && ((int) $counts[1] !== strlen($channels) || (int) $counts[2] !== 0))) {
                throw new UnexpectedValueException('Unsupported TIFF channel layout.');
            }
        }
        $icc = $page->getImageProfiles('icc')['icc'] ?? null;
        return [
            'width' => $page->getImageWidth(),
            'height' => $page->getImageHeight(),
            'depth' => $depth,
            'colorspace' => $colorspace,
            'channels' => $channels,
            'orientation' => $orientation === 'undefined' ? 'topleft' : $orientation,
            'icc' => $icc === null ? null : md5($icc),
        ];
    }

    /** Bound ImageMagick's pixel cache even when a page needs a special colour conversion. */
    private static function readConvertedPage(string $path, int $index, Imagick $header): array
    {
        $width = $header->getImageWidth();
        $height = $header->getImageHeight();
        if ($width < 1 || $height < 1 || $height > intdiv(1_000_000, $width)) {
            throw new UnexpectedValueException('This TIFF needs a colour or sample conversion that cannot be streamed safely.');
        }
        $page = new Imagick('TIFF:' . $path . '[' . $index . ']');
        if ($page->getNumberImages() !== 1 || $page->getImageWidth() !== $width || $page->getImageHeight() !== $height) {
            throw new UnexpectedValueException('Unexpected TIFF page returned for colour conversion.');
        }
        $properties = self::properties($page, true);
        $properties['pixels'] = self::pixelDigest($page, $properties['channels'], $properties['depth']);
        return $properties;
    }

    private static function pixelDigest(Imagick $page, string $channels, int $depth): string
    {
        // Fixed channel order, unsigned 8- or 16-bit samples, network byte order.
        // This is independent of native endianness and ImageMagick's internal signature format.
        $storage = $depth <= 8 ? Imagick::PIXEL_CHAR : Imagick::PIXEL_SHORT;
        $encoding = $depth <= 8 ? 'C*' : 'n*';
        $width = $page->getImageWidth();
        $height = $page->getImageHeight();
        $pixelsPerBatch = intdiv(65536, strlen($channels));
        $rowsPerBatch = max(1, intdiv($pixelsPerBatch, $width));
        $hash = hash_init('sha256');

        for ($y = 0; $y < $height; $y += $rowsPerBatch) {
            $rows = min($rowsPerBatch, $height - $y);
            for ($x = 0; $x < $width; $x += $pixelsPerBatch) {
                $columns = min($pixelsPerBatch, $width - $x);
                $samples = $page->exportImagePixels($x, $y, $columns, $rows, $channels, $storage);
                if (!is_array($samples) || count($samples) !== $columns * $rows * strlen($channels)) {
                    throw new UnexpectedValueException('Incomplete TIFF pixel data.');
                }
                hash_update($hash, pack($encoding, ...$samples));
            }
        }
        return hash_final($hash);
    }
}

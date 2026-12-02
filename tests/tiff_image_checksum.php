<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Util\TiffImageChecksum;

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

TiffImageChecksum::checkRequirements();

$path = tempnam(sys_get_temp_dir(), 'image-checksum-');
$digest = static function (Imagick ...$pages) use ($path): string {
    $image = new Imagick();
    foreach ($pages as $page) {
        $image->addImage($page);
    }
    $image->writeImages('TIFF:' . $path, true);
    return TiffImageChecksum::calculate($path);
};

try {
    $base = new Imagick();
    $base->newImage(2, 1, new ImagickPixel('rgb(12,46,163)'), 'TIFF');
    $base->setImageDepth(8);
    $base->importImagePixels(0, 0, 2, 1, 'RGB', Imagick::PIXEL_CHAR, [12, 46, 163, 44, 55, 66]);
    $original = $digest($base);
    $wholeFile = md5_file($path);
    // Calculated independently from the six RGB bytes and the documented v1 field order.
    check($original === '60ccecb48f624370390c97e935ac0922', 'The portable v1 checksum changed.');

    $edited = clone $base;
    $edited->setImageProperty('comment', 'Updated photographer credit');
    check($digest($edited) === $original && md5_file($path) !== $wholeFile, 'A descriptive edit must change only the file MD5.');
    $edited->setImageCompression(Imagick::COMPRESSION_LZW);
    check($digest($edited) === $original, 'Lossless compression must preserve the image checksum.');

    // Cross tile boundaries and both padded edges. Each component varies with its position.
    $width = 37;
    $height = 29;
    foreach ([8, 16] as $bits) {
        if ($bits > Imagick::getQuantumDepth()['quantumDepthLong']) {
            continue;
        }
        $samples = [];
        for ($i = 0; $i < $width * $height * 3; ++$i) {
            $samples[] = ($i * 331 + 17) % (1 << $bits);
        }
        $pixels = pack($bits === 8 ? 'C*' : 'n*', ...$samples);
        $maxSample = (1 << $bits) - 1;
        $pattern = new Imagick();
        $pattern->readImageBlob("P6\n$width $height\n$maxSample\n" . $pixels);
        $expected = md5(json_encode([[
            'width' => $width, 'height' => $height, 'depth' => $bits, 'colorspace' => 'srgb',
            'channels' => 'RGB', 'orientation' => 'topleft', 'icc' => null,
            'pixels' => hash('sha256', $pixels),
        ]], JSON_THROW_ON_ERROR));
        $pattern->setImageCompression(Imagick::COMPRESSION_LZW);
        foreach (['strip' => 'TIFF:', 'tile' => 'TIFF64:'] as $layout => $format) {
            $writer = clone $pattern;
            if ($layout === 'tile') {
                $writer->setOption('tiff:tile-geometry', '16x16');
            }
            $writer->writeImage($format . $path);
            check(TiffImageChecksum::calculate($path) === $expected, "$layout must preserve all $bits-bit samples in row order.");
        }
    }

    $edited = clone $base;
    $edited->importImagePixels(1, 0, 1, 1, 'RGB', Imagick::PIXEL_CHAR, [44, 56, 66]);
    $different = $digest($edited);
    check($different !== $original, 'A single pixel component must count.');
    check($digest($base, $base) !== $original && $digest($base, $edited) !== $digest($edited, $base)
        && $digest($base, $base) !== $digest($base, $edited), 'Page count, order and the entire second page must count.');

    $edited = clone $base;
    $edited->setImageOrientation(Imagick::ORIENTATION_RIGHTTOP);
    check($digest($edited) !== $original, 'A changed viewing orientation must count.');
    $edited = clone $base;
    $edited->extentImage(3, 1, 0, 0);
    check($digest($edited) !== $original, 'A changed canvas must count.');

    // Minimal synthetic ICC header. Only its exact embedded bytes matter here.
    $profile = substr_replace(str_repeat("\0", 132), pack('N', 132), 0, 4);
    $profile = substr_replace($profile, 'mntrRGB XYZ ', 12, 12);
    $profile = substr_replace($profile, 'acsp', 36, 4);
    $edited = clone $base;
    $edited->setImageProfile('icc', $profile);
    $withProfile = $digest($edited);
    $edited->setImageProfile('icc', substr_replace($profile, 'test', 80, 4));
    check($withProfile !== $original && $digest($edited) !== $withProfile, 'An added or changed ICC profile must count.');

    foreach (['gray(40%)', 'cmyk(20%,30%,40%,5%)', 'rgba(10,20,30,0.5)'] as $color) {
        $page = new Imagick();
        $page->newImage(2, 1, new ImagickPixel($color), 'TIFF');
        $page->setImageDepth(8);
        $before = $digest($page);
        $page->setImageProperty('comment', 'Different credit');
        check($digest($page) === $before, $color . ' must survive a descriptive edit.');
        if (str_starts_with($color, 'rgba')) {
            $page->importImagePixels(0, 0, 1, 1, 'A', Imagick::PIXEL_CHAR, [200]);
            check($digest($page) !== $before, 'A changed alpha sample must count.');
        } elseif (str_starts_with($color, 'cmyk')) {
            $page->importImagePixels(0, 0, 1, 1, 'K', Imagick::PIXEL_CHAR, [123]);
            check($digest($page) !== $before, 'The CMYK black channel must count.');
        }
    }

    $deep = new Imagick();
    $deep->newImage(2, 1, new ImagickPixel('#75302710c350'), 'TIFF');
    $deep->setImageDepth(16);
    if (Imagick::getQuantumDepth()['quantumDepthLong'] >= 16) {
        $before = $digest($deep);
        $oneBit = new Imagick();
        $oneBit->newImage(2, 1, new ImagickPixel('#75312710c350'), 'TIFF');
        $oneBit->setImageDepth(16);
        check($digest($oneBit) !== $before, 'The least significant bit of a 16-bit sample must count.');
        foreach (['lsb' => 'II', 'msb' => 'MM'] as $endian => $header) {
            $deep->setOption('tiff:endian', $endian);
            $deep->writeImage('TIFF:' . $path);
            check(file_get_contents($path, false, null, 0, 2) === $header && TiffImageChecksum::calculate($path) === $before,
                'Both TIFF byte orders must produce the same 16-bit checksum.');
        }
    }
    $deep->setImageDepth(32);
    $deep->setOption('quantum:format', 'floating-point');
    $deep->writeImage('TIFF:' . $path);
    try {
        TiffImageChecksum::calculate($path);
        throw new RuntimeException('Floating-point TIFFs must use the whole-file fallback.');
    } catch (UnexpectedValueException $e) {
        check(str_contains($e->getMessage(), 'precision'), 'Unexpected reason for rejecting the floating-point TIFF.');
    }

    // The fingerprint must still work when ImageMagick cannot cache the decoded image in RAM or on disk.
    $wide = new Imagick();
    $wide->newImage(512, 512, new ImagickPixel('rgb(12,46,163)'), 'TIFF');
    $wide->setImageDepth(8);
    $wide->writeImage('TIFF:' . $path);
    $wide->clear();
    $expected = TiffImageChecksum::calculate($path);
    $limits = [Imagick::RESOURCETYPE_MEMORY => 65536, Imagick::RESOURCETYPE_MAP => 0, Imagick::RESOURCETYPE_DISK => 0];
    $previous = [];
    try {
        foreach ($limits as $type => $limit) {
            $previous[$type] = Imagick::getResourceLimit($type);
            Imagick::setResourceLimit($type, min($previous[$type], $limit));
        }
        check(TiffImageChecksum::calculate($path) === $expected, 'A full-image pixel cache must not be needed.');
    } finally {
        foreach ($previous as $type => $limit) {
            Imagick::setResourceLimit($type, $limit);
        }
    }

    $converted = new Imagick();
    $converted->newImage(1001, 1000, new ImagickPixel('rgba(255,0,0,0.5)'), 'TIFF');
    $converted->setImageDepth(8);
    $converted->setOption('tiff:alpha', 'associated');
    $converted->writeImage('TIFF:' . $path);
    $converted->clear();
    try {
        TiffImageChecksum::calculate($path);
        throw new RuntimeException('An oversized colour conversion must leave the image checksum unavailable.');
    } catch (UnexpectedValueException $e) {
        check(str_contains($e->getMessage(), 'conversion'), 'Unexpected reason for declining a large colour conversion.');
    }

    // Directory first, then just one of the three declared grayscale scanlines.
    $tags = [256 => [4, 3], 257 => [4, 3], 258 => [3, 8], 259 => [3, 1], 262 => [3, 1],
        273 => [4, 8 + 2 + 9 * 12 + 4], 277 => [3, 1], 278 => [4, 3], 279 => [4, 9]];
    $fixture = 'II' . pack('vVv', 42, 8, count($tags));
    foreach ($tags as $tag => [$type, $value]) {
        $fixture .= pack('vvVV', $tag, $type, 1, $value);
    }
    file_put_contents($path, $fixture . pack('V', 0) . 'abc');
    try {
        TiffImageChecksum::calculate($path);
        throw new RuntimeException('An incomplete strip must never produce an image checksum.');
    } catch (UnexpectedValueException|ImagickException $e) {
        // The metadata reader or libtiff can report the short strip.
    }
    check($digest($base) === $original, 'A failed TIFF must not affect the next resource.');
    echo "PASS: TIFF v1 pixels, metadata, pages, strips, tiles, byte order, bounded decoding and incomplete inputs\n";
} finally {
    unlink($path);
}

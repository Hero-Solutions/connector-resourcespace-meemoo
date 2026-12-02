<?php

namespace App\Util;

use FFI;
use FFI\CData;
use HashContext;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use UnexpectedValueException;

/** Reads unsigned TIFF samples in display-row order, without a full-image pixel cache. */
#[Exclude]
final class TiffPixelReader
{
    // TIFF 6.0 field numbers and field types are part of the on-disk specification.
    private const WIDTH = 256, HEIGHT = 257, BITS_PER_SAMPLE = 258, PHOTOMETRIC = 262;
    private const SAMPLES_PER_PIXEL = 277, PLANAR_CONFIGURATION = 284;
    private const TILE_WIDTH = 322, TILE_HEIGHT = 323, EXTRA_SAMPLES = 338, SAMPLE_FORMAT = 339;
    private const MAX_BUFFER = 32 * 1024 * 1024;

    private function __construct(private FFI $lib, private CData $tiff, private CData $readError) {}

    public static function open(string $path): self
    {
        $library = self::loadLibrary();
        $readError = $library->new('int');
        $options = $library->TIFFOpenOptionsAlloc();
        if ($options === null) {
            throw new UnexpectedValueException('Could not allocate TIFF reader options.');
        }
        try {
            $library->TIFFOpenOptionsSetMaxSingleMemAlloc($options, self::MAX_BUFFER);
            // ImageMagick also installs process-wide libtiff handlers. Keep messages for our handle local.
            $handler = self::messageHandler($library);
            $library->TIFFOpenOptionsSetErrorHandlerExtR($options, $handler, FFI::addr($readError));
            $library->TIFFOpenOptionsSetWarningHandlerExtR($options, $handler, null);
            // No file mapping. Let libtiff split a single large uncompressed strip into smaller strips.
            if (PHP_OS_FAMILY === 'Windows') {
                $encoded = iconv('UTF-8', 'UTF-16LE', $path . "\0");
                if ($encoded === false) {
                    throw new UnexpectedValueException('Invalid TIFF filename.');
                }
                $name = $library->new('uint16_t[' . intdiv(strlen($encoded), 2) . ']');
                FFI::memcpy($name, $encoded, strlen($encoded));
                $tiff = $library->TIFFOpenWExt($name, 'rmC', $options);
            } else {
                $tiff = $library->TIFFOpenExt($path, 'rmC', $options);
            }
        } finally {
            $library->TIFFOpenOptionsFree($options);
        }
        if ($tiff === null || $readError->cdata !== 0) {
            if ($tiff !== null) {
                $library->TIFFClose($tiff);
            }
            throw new UnexpectedValueException('Could not open the TIFF for streaming.');
        }
        return new self($library, $tiff, $readError);
    }

    private static function messageHandler(FFI $lib): CData
    {
        static $callbacks;
        if ($callbacks === null) {
            // Keep one native callback alive for all handles in this CLI process.
            $callbacks = $lib->new('TiffMessageHandler[1]');
            $callbacks[0] = static function ($tiff, $error) use ($lib): int {
                if ($error !== null) {
                    $lib->cast('int *', $error)[0] = 1;
                }
                return 1;
            };
        }
        return $callbacks[0];
    }

    public static function loadLibrary(): FFI
    {
        static $library;
        if ($library !== null) {
            return $library;
        }
        if (!class_exists(FFI::class)) {
            throw new UnexpectedValueException('The PHP CLI FFI extension is required for streaming TIFF pixels.');
        }

        $declarations = <<<'C'
            typedef struct tiff TIFF;
            typedef struct TIFFOpenOptions TIFFOpenOptions;
            typedef int (*TiffMessageHandler)(TIFF *, void *, const char *, const char *, void *);
            TIFFOpenOptions *TIFFOpenOptionsAlloc(void);
            void TIFFOpenOptionsFree(TIFFOpenOptions *);
            void TIFFOpenOptionsSetMaxSingleMemAlloc(TIFFOpenOptions *, intptr_t);
            void TIFFOpenOptionsSetErrorHandlerExtR(TIFFOpenOptions *, TiffMessageHandler, void *);
            void TIFFOpenOptionsSetWarningHandlerExtR(TIFFOpenOptions *, TiffMessageHandler, void *);
            TIFF *TIFFOpenExt(const char *, const char *, TIFFOpenOptions *);
            void TIFFClose(TIFF *);
            int TIFFLastDirectory(TIFF *);
            int TIFFReadDirectory(TIFF *);
            int TIFFGetFieldDefaulted(TIFF *, uint32_t, ...);
            int TIFFIsTiled(TIFF *);
            uint64_t TIFFScanlineSize64(TIFF *);
            int TIFFReadScanline(TIFF *, void *, uint32_t, uint16_t);
            uint64_t TIFFTileSize64(TIFF *);
            intptr_t TIFFReadTile(TIFF *, void *, uint32_t, uint32_t, uint32_t, uint16_t);
            void TIFFSwabArrayOfShort(uint16_t *, intptr_t);
            C;
        if (PHP_OS_FAMILY === 'Windows') {
            $declarations .= ' TIFF *TIFFOpenWExt(const uint16_t *, const char *, TIFFOpenOptions *);';
        }
        $names = match (PHP_OS_FAMILY) {
            'Windows' => [dirname(PHP_BINARY) . '/CORE_RL_tiff_.dll', 'libtiff-6.dll', 'libtiff.dll'],
            'Darwin' => ['libtiff.dylib'],
            default => ['libtiff.so.6', 'libtiff.so'],
        };
        foreach ($names as $name) {
            try {
                $library = FFI::cdef($declarations, $name);
                return $library;
            } catch (\FFI\Exception $e) {
                $lastError = $e;
            }
        }
        throw new UnexpectedValueException('Streaming TIFF pixels requires libtiff 4.5 or later and PHP CLI FFI access.', 0, $lastError);
    }

    public function close(): void
    {
        $this->lib->TIFFClose($this->tiff);
    }

    public function nextPage(): bool
    {
        if ($this->readError->cdata !== 0) {
            throw new UnexpectedValueException('libtiff reported an error reading the image.');
        }
        if ($this->lib->TIFFLastDirectory($this->tiff)) {
            return false;
        }
        if (!$this->lib->TIFFReadDirectory($this->tiff)) {
            throw new UnexpectedValueException('Could not read the next TIFF page.');
        }
        return true;
    }

    private function field(int $tag, string $type = 'uint16_t'): int
    {
        $value = $this->lib->new($type);
        if (!$this->lib->TIFFGetFieldDefaulted($this->tiff, $tag, FFI::addr($value))) {
            throw new UnexpectedValueException('Missing TIFF field ' . $tag . '.');
        }
        return $value->cdata;
    }

    /** Null means this layout needs colour or sample conversion by ImageMagick. */
    public function readPage(array $page): ?array
    {
        $width = $page['width'];
        $height = $page['height'];
        $depth = $page['depth'];
        if ($width < 1 || $height < 1
            || $width !== $this->field(self::WIDTH, 'uint32_t') || $height !== $this->field(self::HEIGHT, 'uint32_t')) {
            throw new UnexpectedValueException('TIFF readers disagree on the page dimensions.');
        }
        if ($this->field(self::SAMPLE_FORMAT) !== 1) {
            throw new UnexpectedValueException('Unsupported TIFF sample precision.');
        }
        $channels = match ($this->field(self::PHOTOMETRIC)) {
            1 => 'R',    // Black-is-zero grayscale.
            2 => 'RGB',
            5 => 'CMYK',
            default => null,
        };
        $sampleCount = $this->field(self::SAMPLES_PER_PIXEL);
        if ($sampleCount < 1 || $sampleCount > 5) {
            throw new UnexpectedValueException('Unsupported TIFF sample count.');
        }
        $tiled = $this->lib->TIFFIsTiled($this->tiff);
        if ($tiled && $this->lib->TIFFTileSize64($this->tiff) > self::MAX_BUFFER) {
            throw new UnexpectedValueException('Oversized TIFF tile.');
        }
        if ($channels === null || $channels !== $page['channels']
            || !in_array($depth, [8, 16], true) || $depth !== $this->field(self::BITS_PER_SAMPLE)
            || $this->field(self::PLANAR_CONFIGURATION) !== 1) {
            return null;
        }
        $count = $this->lib->new('uint16_t');
        $types = $this->lib->new('uint16_t *');
        $this->lib->TIFFGetFieldDefaulted($this->tiff, self::EXTRA_SAMPLES, FFI::addr($count), FFI::addr($types));
        if ($count->cdata > 0) {
            if ($count->cdata !== 1 || FFI::isNull($types) || $types[0] !== 2) {
                return null; // Associated alpha needs unpremultiplication.
            }
            $channels .= 'A';
        }
        if (strlen($channels) !== $sampleCount) {
            return null;
        }

        $bytesPerPixel = strlen($channels) * intdiv($depth, 8);
        $swap = $depth === 16 && pack('S', 1) === "\x01\x00";
        $hash = hash_init('sha256');
        if ($tiled) {
            $this->hashTiles($hash, $width, $height, $bytesPerPixel, $swap);
        } else {
            $rowBytes = $width * $bytesPerPixel;
            if ($rowBytes !== $this->lib->TIFFScanlineSize64($this->tiff) || $rowBytes > self::MAX_BUFFER) {
                throw new UnexpectedValueException('Invalid or oversized TIFF row.');
            }
            $row = $this->lib->new("uint8_t[$rowBytes]");
            for ($y = 0; $y < $height; ++$y) {
                if ($this->lib->TIFFReadScanline($this->tiff, $row, $y, 0) !== 1) {
                    throw new UnexpectedValueException('Incomplete TIFF scanline.');
                }
                hash_update($hash, $this->bytes($row, $rowBytes, $swap));
            }
        }
        $page['channels'] = $channels;
        $page['pixels'] = hash_final($hash);
        return $page;
    }

    private function hashTiles(HashContext $hash, int $width, int $height, int $bytesPerPixel, bool $swap): void
    {
        $tileWidth = $this->field(self::TILE_WIDTH, 'uint32_t');
        $tileHeight = $this->field(self::TILE_HEIGHT, 'uint32_t');
        $tileBytes = $this->lib->TIFFTileSize64($this->tiff);
        if ($tileWidth < 1 || $tileHeight < 1 || $tileBytes < 1 || $tileBytes > self::MAX_BUFFER
            || $tileWidth * $bytesPerPixel * $tileHeight !== $tileBytes) {
            throw new UnexpectedValueException('Invalid or oversized TIFF tile.');
        }
        $rowBytes = $width * $bytesPerPixel;
        if ($rowBytes > self::MAX_BUFFER) {
            throw new UnexpectedValueException('Oversized TIFF row.');
        }
        $buffer = $this->lib->new("uint8_t[$tileBytes]");
        $tileRowBytes = $tileWidth * $bytesPerPixel;
        $rowsPerBatch = min(256, intdiv(self::MAX_BUFFER, $rowBytes));
        for ($y = 0; $y < $height; $y += $tileHeight) {
            $heightInImage = min($tileHeight, $height - $y);
            for ($offset = 0; $offset < $heightInImage; $offset += $rowsPerBatch) {
                $rowCount = min($rowsPerBatch, $heightInImage - $offset);
                $rows = array_fill(0, $rowCount, '');
                for ($x = 0; $x < $width; $x += $tileWidth) {
                    if ($this->lib->TIFFReadTile($this->tiff, $buffer, $x, $y, 0, 0) !== $tileBytes) {
                        throw new UnexpectedValueException('Incomplete TIFF tile.');
                    }
                    // Visit adjacent tiles left to right and leave out padding at the image edges.
                    $length = min($tileWidth, $width - $x) * $bytesPerPixel;
                    for ($r = 0; $r < $rowCount; ++$r) {
                        $firstByte = ($offset + $r) * $tileRowBytes;
                        $rows[$r] .= $this->bytes(FFI::addr($buffer[$firstByte]), $length, $swap);
                    }
                }
                foreach ($rows as $row) {
                    hash_update($hash, $row);
                }
            }
        }
    }

    private function bytes(CData $buffer, int $size, bool $swap): string
    {
        if ($swap) {
            $this->lib->TIFFSwabArrayOfShort($this->lib->cast('uint16_t *', FFI::addr($buffer[0])), intdiv($size, 2));
        }
        return FFI::string($buffer, $size);
    }
}

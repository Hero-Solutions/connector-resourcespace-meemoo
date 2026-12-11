<?php

declare(strict_types=1);

namespace App\Backfill;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Descriptive and technical evidence only. None of these fields changes the v1 image checksum. */
#[Exclude]
final class ArchiveMetadata
{
    private const OMIT = '/password|passwd|secret|credential|authorization|cookie|token|api.?key|signaturevalue|download.?url|thumbnail|bindata|binarydata|base64|makernote/i';

    public static function text(string $value): ?string
    {
        $value = trim($value);
        if ($value === '' || strlen($value) > 65536 || !preg_match('//u', $value)
            || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]|(?:password|secret|token|signature|api.?key)\s*[=:]|Bearer\s+/i', $value)
            || preg_match('~\A[A-Za-z0-9+/=\s]{1024,}\z~D', $value) && !str_contains($value, ' ')) {
            return null;
        }
        // Links may carry authentication parameters. Keep identifiers and dates as separate fields.
        return preg_replace('~\b(?:https?|s?ftp)://[^\s<>"\']+~iu', '[link]', $value);
    }

    /** Keep repeated fields, their source paths, attributes and order, including all available date fields. */
    public static function xmlFields(\DOMElement $root): array
    {
        $values = [];
        self::collect($root, '', $values);
        return $values;
    }

    private static function collect(\DOMElement $node, string $prefix, array &$values, int $index = 1): void
    {
        if (preg_match(self::OMIT, $node->localName)) {
            return;
        }
        $path = $prefix . '/' . $node->nodeName . ($index > 1 ? "[$index]" : '');
        foreach (['name', 'key', 'label'] as $attribute) {
            if (preg_match(self::OMIT, $node->getAttribute($attribute))) {
                return;
            }
        }
        foreach ($node->attributes as $attribute) {
            if (preg_match(self::OMIT, $attribute->localName) || $attribute->localName === 'href') {
                continue;
            }
            $value = self::text($attribute->value);
            if ($value !== null) {
                $values[$path . '/@' . $attribute->nodeName] = $value;
            }
        }
        $children = [];
        $text = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMElement) {
                $n = ($children[$child->nodeName] ?? 0) + 1;
                $children[$child->nodeName] = $n;
                self::collect($child, $path, $values, $n);
            } elseif ($child instanceof \DOMText) {
                $text .= $child->data;
            }
        }
        $value = self::text($text);
        if ($value !== null) {
            $values[$path] = $value;
        }
    }

    public static function embedded(string $path, string $kind): array
    {
        $headers = new \Imagick();
        $headers->pingImage(strtoupper($kind) . ':' . $path);
        $pages = [];
        foreach ($headers as $page) {
            $data = [
                'width' => $page->getImageWidth(), 'height' => $page->getImageHeight(),
                'depth' => $page->getImageDepth(), 'colorspace' => $page->identifyFormat('%[colorspace]'),
                'orientation' => $page->identifyFormat('%[orientation]'),
                'compression' => $page->identifyFormat('%[compression]'),
                'resolution' => $page->getImageResolution(), 'units' => $page->getImageUnits(),
            ];
            foreach ($page->getImageProperties('*', true) as $name => $raw) {
                // Ignore filesystem dates of the temporary copy and decoder-generated bookkeeping.
                if (!preg_match('/^(?:exif:|tiff:|iptc:|photoshop:|comment$|copyright$|label$)/i', $name)
                    || preg_match(self::OMIT, $name)) {
                    continue;
                }
                $value = self::text((string) $raw);
                if ($value !== null) {
                    $data['properties'][$name] = $value;
                }
            }
            foreach ($page->getImageProfiles('*', true) as $name => $raw) {
                $data['profiles'][$name] = ['bytes' => strlen($raw), 'sha256' => hash('sha256', $raw)];
                if (strtolower($name) === 'xmp' && !str_contains($raw, '<!DOCTYPE')) {
                    $doc = new \DOMDocument();
                    if (@$doc->loadXML($raw, LIBXML_NONET) && $doc->documentElement) {
                        $data['xmp'] = self::xmlFields($doc->documentElement);
                    }
                } elseif (strtolower($name) === 'iptc') {
                    foreach (iptcparse($raw) ?: [] as $tag => $entries) {
                        foreach ($entries as $entry) {
                            $value = self::text($entry);
                            if ($value !== null) {
                                $data['iptc'][$tag][] = $value;
                            }
                        }
                    }
                }
            }
            $pages[] = $data;
        }
        return $pages;
    }
}

<?php

declare(strict_types=1);

namespace App\Backfill;

use DateTimeImmutable;
use DateTimeZone;

/** Reconstructs edits to the file offload time and MD5. The metadata-sync time is a different field. */
final class OffloadHistory
{
    public static function md5(mixed $value): ?string
    {
        $value = strtolower(trim((string) $value));
        return preg_match('/^[a-f0-9]{32}$/D', $value) ? $value : null;
    }

    public static function uploadTime(mixed $value): ?int
    {
        $value = trim((string) $value);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D', $value)) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $value);
        return $date && !DateTimeImmutable::getLastErrors() ? $date->getTimestamp() : null;
    }

    public static function edits(array $log, array $fields, array $names, string $connectorUser): array
    {
        $byRef = $byTitle = $current = [];
        foreach ($fields as $field) {
            $key = array_search($field['name'], $names, true);
            if ($key === false) {
                continue;
            }
            if (!empty($field['ref'])) {
                $byRef[$field['ref']] = $key;
            }
            $byTitle[$field['title']] = $key;
            $current[$key] = $field['value'];
        }
        $events = [];
        foreach ($log as $row) {
            $key = !empty($row['resource_type_field'])
                ? ($byRef[$row['resource_type_field']] ?? null)
                : ($byTitle[$row['title']] ?? null);
            if ($key === null || ($row['type'] ?? 'e') !== 'e') {
                continue;
            }
            $user = $row['username'] ?? $row['user'] ?? $row['fullname'] ?? '';
            $events[] = [
                'ref' => (int) ($row['ref'] ?? 0),
                'date' => $row['date'],
                'field' => $key,
                'actor' => $user,
                'connector' => $connectorUser !== '' && strcasecmp((string) $user, $connectorUser) === 0,
                'before' => $row['previous_value'] ?? null,
                'after' => $row['new_value'] ?? null,
                'diff' => (string) ($row['diff'] ?? ''),
            ];
        }
        // A log row can contain only the previous value. The next edit of the same field tells us
        // what its value was in between. ResourceSpace log references order edits within a second.
        usort($events, static fn ($a, $b) => $b['ref'] <=> $a['ref']);
        $hasLaterMd5Edit = false;
        foreach ($events as &$event) {
            $key = $event['field'];
            if ($event['ref'] < 1) {
                continue;
            }
            $event['after'] ??= self::diffValue($event['diff'], $key, '+') ?? ($current[$key] ?? null);
            $event['before'] ??= self::diffValue($event['diff'], $key, '-');
            if ($key === 'time' && $hasLaterMd5Edit) {
                $event['md5_before_later_edit'] = self::md5($current['md5'] ?? null);
            }
            $current[$key] = $event['before'];
            if ($key === 'md5') {
                $hasLaterMd5Edit = true;
            }
        }
        unset($event);
        return $events;
    }

    public static function singleKeptTime(array $history, mixed $current): ?int
    {
        $time = self::uploadTime($current);
        foreach ($history as $edit) {
            if ($edit['field'] === 'time' && (!$edit['connector'] || self::uploadTime($edit['after']) !== $time
                || (self::uploadTime($edit['before']) !== null && self::uploadTime($edit['before']) !== $time))) {
                return null;
            }
        }
        return $time;
    }

    private static function diffValue(string $diff, string $field, string $sign): ?string
    {
        // Only accept a complete value explicitly marked as added or removed.
        // Descriptive text, an unlabelled hash or a partial word diff cannot establish a receipt.
        $marker = preg_quote($sign, '/');
        if (preg_match_all('/(?:^|\s)(?:\[' . $marker . '\]|' . $marker . ')[ \t]*([^<>\r\n]+?)(?=\s+(?:\[[+-]\]|[+-])|\r?\n|$)/',
                $diff, $matches) !== 1) {
            return null;
        }
        $value = trim($matches[1][0]);
        return match ($field) {
            'md5' => self::md5($value),
            'time' => self::uploadTime($value) !== null ? $value : null,
            'status' => $value,
            default => null,
        };
    }

    /** Returns only unambiguous original file MD5 => upload epoch pairs for this resource. */
    public static function uploadTimes(array $events, array $rows, ?string $previewMd5, array $pendingStatuses): array
    {
        $eligible = array_filter($rows, static fn ($row, $md5) => $row['state'] !== 'replacement' && $md5 !== $previewMd5,
            ARRAY_FILTER_USE_BOTH);
        $proposed = [];
        foreach ($events as $time) {
            $epoch = self::uploadTime($time['after']);
            if ($time['field'] !== 'time' || !$time['connector'] || !$time['ref'] || $epoch === null) {
                continue;
            }
            $when = self::logClock($time['date']);
            if ($when === null) {
                continue;
            }
            $hashes = [];
            $ambiguous = false;
            $markedPending = false;
            foreach ($events as $edit) {
                if ($edit['ref'] === $time['ref']) {
                    continue;
                }
                $editWhen = self::logClock($edit['date']);
                if ($editWhen === null || abs($editWhen - $when) > 60) {
                    continue;
                }
                // The old connector could set the MD5 just after the time. The current one sets it just before.
                // Two uploads or a finalization/replacement in the same interval cannot safely be disentangled.
                if (!$edit['ref'] || $edit['field'] === 'time' || $edit['field'] === 'filename'
                    || ($edit['field'] === 'status' && !in_array($edit['after'], $pendingStatuses, true))) {
                    $ambiguous = true;
                    break;
                }
                if ($edit['field'] === 'status' && $edit['connector']) {
                    $markedPending = true;
                }
                if ($edit['field'] === 'md5') {
                    $md5 = self::md5($edit['after']);
                    if (!$edit['connector'] || $md5 === null) {
                        $ambiguous = true;
                        break;
                    }
                    $hashes[$md5] = true;
                }
            }
            if ($ambiguous || count($hashes) > 1) {
                continue;
            }
            $md5 = array_key_first($hashes);
            // Proximity alone cannot link a file to a delivery. Require the connector's Pending
            // transition or independent evidence of the sole original from a subsequent MD5 edit.
            $previous = count($eligible) === 1 ? ($time['md5_before_later_edit'] ?? null) : null;
            if ($md5 === null) {
                $md5 = $previous;
            } elseif (!$markedPending && $md5 !== $previous) {
                continue;
            }
            if ($md5 !== null && isset($eligible[$md5])) {
                $proposed[$md5][$epoch] = true;
            }
        }
        $result = [];
        foreach ($proposed as $md5 => $times) {
            if (count($times) === 1) {
                $result[$md5] = array_key_first($times);
            }
        }
        return $result;
    }

    private static function logClock(string $value): ?int
    {
        // Only compare two audit-clock readings. Never use this local wall clock as an upload time.
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
        return $date && !DateTimeImmutable::getLastErrors() ? $date->getTimestamp() : null;
    }
}

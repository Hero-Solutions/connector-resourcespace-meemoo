<?php

declare(strict_types=1);

namespace App\Backfill;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final class ArchiveReport
{
    private const RECEIPT_COLUMNS = ['file_checksum', 'resource_id', 'tiff_image_md5_v1', 'uploaded_at', 'file_state', 'source_file_modified'];

    public static function invalidDownload(array $asset, array $result): string
    {
        return match (true) {
            !ArchiveSnapshot::md5($result['md5'] ?? '') => 'invalid_file_digest',
            $asset['md5'] !== null && $result['md5'] !== $asset['md5'] => 'archive_md5_mismatch',
            !in_array($result['kind'], ['tiff', 'jpeg'], true) => 'unsupported_format',
            $result['image'] === null => 'unreadable_image',
            $result['kind'] === 'tiff' && !ArchiveSnapshot::md5($result['image']) => 'invalid_image_digest',
            $result['kind'] === 'jpeg' && !preg_match('/^[a-f0-9]{64}$/D', $result['image']) => 'invalid_image_digest',
            default => '',
        };
    }

    public static function compare(ArchiveSnapshot $s, ArchiveJournal $j, int $id, ?array $download, bool $verified): string
    {
        if (!$verified && $s->kept($id)) {
            return 'archive_unverified';
        }
        return self::compareMeasurements($s, $j, $id, $download);
    }

    private static function compareMeasurements(ArchiveSnapshot $s, ArchiveJournal $j, int $id, ?array $download): string
    {
        if (!$s->kept($id)) {
            return isset($s->replacements[$id]) ? 'not_retained' : ($j->errors["rs-$id"] ?? 'unknown_rs_status');
        }
        $rs = $s->original($id, $j);
        if (!$download) {
            return 'archive_unverified';
        }
        if (!$rs) {
            return $j->errors["rs-$id"] ?? 'rs_unavailable';
        }
        if ($rs['md5'] === $download['md5'] && $download['image'] !== null) {
            return $rs['image'] === $download['image'] ? 'same_file' : 'measurement_conflict';
        }
        if ($rs['image'] === null || $download['image'] === null || $rs['kind'] !== $download['kind']) {
            return 'not_comparable';
        }
        return $rs['image'] === $download['image'] ? 'same_image' : 'different_image';
    }

    private static function line($file, array $fields): void
    {
        $clean = array_map(static fn ($value) => str_replace(["\t", "\r", "\n"], ' ', (string) $value), $fields);
        ArchiveJournal::put($file, implode("\t", $clean) . "\n");
    }

    private static function inputReceipt(array $row): array
    {
        return array_combine(self::RECEIPT_COLUMNS, array_map(static fn ($v) => $v === 'NULL' ? null : $v, $row));
    }

    private static function replacementHint(ArchiveSnapshot $s, array $row): ?string
    {
        [$md5, $id, , , $state] = $row;
        return match (true) {
            $state === 'replacement' => 'local_replacement',
            $state === 'NULL' && isset($s->replacements[$id]) && ($s->resources[$id]['md5'] ?? null) === $md5 => 'possible_replacement',
            default => null,
        };
    }

    /** Report every archive version and every input resource, even on a limited or interrupted run. */
    public static function save(ArchiveSnapshot $s, ArchiveJournal $j, ?int $only = null): array
    {
        $paths = ['comparison.tsv', 'resources.tsv', 'unverified_receipts.tsv', 'file_checksums.tsv', 'meemoo.jsonl', 'review_candidates.tsv'];
        $files = [];
        $receiptHashesById = [];
        foreach ($s->rows as $hash => $row) {
            $receiptHashesById[(int) $row[1]][] = $hash;
        }
        $summary = $counts = $patch = $conflicts = $covered = [];
        $verifiedCount = $review = $bytes = $unverified = $previews = 0;
        try {
            foreach ($paths as $path) {
                $files[] = ArchiveJournal::open("$j->dir/$path.part", 'wb');
            }
            [$versions, $resources, $missing, $tsv, $details, $manual] = $files;
            self::line($versions, ['resource_id', 'collection', 'asset', 'media', 'preservation_md5', 'download_md5',
                'format', 'archive_image', 'verification', 'receipt', 'rs_source', 'rs_file_md5', 'rs_image',
                'comparison', 'rs_metadata_md5', 'rs_filename', 'bytes', 'download_check', 'measured_comparison']);
            self::line($manual, ['resource_id', 'collection', 'asset', 'media', 'preservation_md5', 'download_md5', 'download_sha256',
                'format', 'archive_image', 'rs_image', 'measured_comparison', 'verification', 'download_check', 'receipt',
                'candidate_file_md5s', 'chosen_file_md5', 'decision', 'note']);
            foreach ($s->versions() as $key => $asset) {
                $id = $asset['id'];
                $md5 = $asset['md5'];
                $download = $j->results[$key] ?? null;
                $rs = $s->original($id, $j);
                $source = isset($j->originals[$id]) ? 'download' : (isset($s->cached[$id]) ? 'snapshot' : '');
                $bytes += $download['bytes'] ?? 0;
                $exportError = $j->errors[$key] ?? null;
                if ($download === null) {
                    $downloadCheck = $exportError ?? (isset($j->jobs[$key]) ? 'export_pending' : 'not_downloaded');
                } else {
                    $downloadCheck = self::invalidDownload($asset, $download);
                    if ($downloadCheck === '') {
                        $downloadCheck = $md5 === null ? 'missing_preservation_md5' : 'matches_preservation_md5';
                    }
                }
                $verification = $s->issue($asset) ?: ($exportError ?? $downloadCheck);
                if ($verification === 'matches_preservation_md5') {
                    $verification = 'verified';
                }
                $verified = $verification === 'verified';
                $verifiedCount += (int) $verified;
                $comparison = self::compare($s, $j, $id, $download, $verified);
                $measuredComparison = $download === null ? null : $comparison;
                if ($measuredComparison === 'archive_unverified') {
                    $measuredComparison = self::compareMeasurements($s, $j, $id, $download);
                }
                $row = $s->rows[$md5 ?? ''] ?? null;
                $receipt = match (true) {
                    !$row => 'unknown_checksum',
                    (int) $row[1] !== $id => 'other_resource',
                    $row[4] === 'replacement' => 'replacement_conflict',
                    !$verified => 'not_verified',
                    $download['kind'] !== 'tiff' => 'file_only',
                    $row[2] !== 'NULL' && $row[2] !== $download['image'] => 'existing_checksum_conflict',
                    $row[2] !== 'NULL' => 'already_known',
                    default => 'fill',
                };
                if (in_array($receipt, ['fill', 'already_known', 'file_only'], true)) {
                    $covered[$md5] = true;
                }
                if ($receipt === 'fill') {
                    if (isset($patch[$md5]) && $patch[$md5] !== $download['image']) {
                        $conflicts[$md5] = true;
                        $receipt = 'inconsistent_measurements';
                    }
                    $patch[$md5] = $download['image'];
                }
                $match = in_array($comparison, ['same_file', 'same_image'], true);
                $different = $comparison === 'different_image';
                $problem = !$verified || !in_array($receipt, ['fill', 'already_known', 'file_only'], true)
                    || (!$match && $comparison !== 'not_retained');
                $summary[$id] ??= [0, 0, 0, 0, 0];
                ++$summary[$id][0];
                $summary[$id][1] += (int) $verified;
                $summary[$id][2] += (int) $match;
                $summary[$id][3] += (int) $different;
                $summary[$id][4] += (int) $problem;
                $evidence = [
                    'format' => 1, 'resource_id' => $id, 'discovery' => $j->linked ? 'resource_links' : 'collection_inventory',
                    'inventory_cutoff' => $j->linked ? null : gmdate('Y-m-d\TH:i:s\Z', $j->cutoff),
                    'archive' => $asset, 'measurement' => $j->detail('result', $key),
                    'verification' => $verification, 'receipt' => $receipt,
                    'download_check' => $downloadCheck, 'export_error' => $exportError, 'measured_comparison' => $measuredComparison,
                    'input_receipt' => $row && (int) $row[1] === $id ? self::inputReceipt($row) : null,
                    'resourcespace' => [
                        'fields' => $s->resources[$id], 'source' => $source ?: null,
                        'measurement' => $j->detail('rs', $id) ?? $rs,
                        'link_error' => $j->linked[$id] ?? null,
                        'error' => $j->errors["rs-$id"] ?? null,
                    ],
                    'comparison' => $comparison,
                ];
                if ($problem) {
                    $candidateHashes = [];
                    $evidence['candidate_receipts'] = [];
                    foreach ($receiptHashesById[$id] as $hash) {
                        $candidate = $s->rows[$hash];
                        $hint = self::replacementHint($s, $candidate);
                        $evidence['candidate_receipts'][] = self::inputReceipt($candidate) + ['replacement_hint' => $hint];
                        if ($hint !== 'local_replacement') {
                            $candidateHashes[] = $hash;
                        }
                    }
                    if ($download !== null) {
                        self::line($manual, [$id, $asset['collection'], $asset['asset'], $asset['media'], $md5, $download['md5'],
                            $evidence['measurement']['sha256'] ?? '', $download['kind'], $download['image'], $rs['image'] ?? '',
                            $measuredComparison, $verification, $downloadCheck, $receipt, implode(',', $candidateHashes), '', '', '']);
                    }
                }
                ArchiveJournal::put($details, json_encode($evidence, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
                self::line($versions, [$id, $asset['collection'], $asset['asset'], $asset['media'], $md5,
                    $download['md5'] ?? '', $download['kind'] ?? '', $download['image'] ?? '', $verification, $receipt,
                    $source, $rs['md5'] ?? '', $rs['image'] ?? '', $comparison, $s->resources[$id]['md5'] ?? '',
                    $s->resources[$id]['filename'] ?? '', $download['bytes'] ?? '', $downloadCheck, $measuredComparison]);
            }
            $patch = array_diff_key($patch, $conflicts);
            $missingById = [];
            self::line($missing, ['resource_id', 'file_checksum', 'file_state', 'reason']);
            self::line($tsv, self::RECEIPT_COLUMNS);
            foreach ($s->rows as $hash => $row) {
                if (!isset($covered[$hash]) || isset($conflicts[$hash])) {
                    $id = (int) $row[1];
                    // Some old replacements still carry the original MD5 in ResourceSpace.
                    // A filename alone can never disqualify a verified archive download.
                    $reason = self::replacementHint($s, $row) ?? 'no_verified_version';
                    if ($reason === 'no_verified_version') {
                        ++$unverified;
                        $missingById[$id] = ($missingById[$id] ?? 0) + 1;
                    } else {
                        ++$previews;
                    }
                    self::line($missing, [$id, $hash, $row[4], $reason]);
                }
                if (isset($patch[$hash])) {
                    $row[2] = $patch[$hash];
                }
                self::line($tsv, $row);
            }
            self::line($resources, ['resource_id', 'rs_status', 'filename', 'versions', 'verified', 'matching', 'different', 'unverified_receipts', 'result', 'review', 'link_error']);
            foreach ($s->resources as $id => $current) {
                [$n, $verified, $matching, $different, $issues] = $summary[$id] ?? [0, 0, 0, 0, 0];
                $result = match (true) {
                    !$n => 'no_archive_record',
                    !$current || empty($current['status']) => 'unknown_rs_status',
                    !$s->kept($id) => 'no_retained_comparison',
                    $matching === $n => 'all_match',
                    $matching > 0 && $different > 0 => 'mixed_versions',
                    $matching > 0 => 'match_incomplete',
                    $different === $n => 'different',
                    default => 'unconfirmed',
                };
                $linkError = $j->linked[$id] ?? ($j->linked ? 'not_checked' : '');
                $needsReview = !$n || $issues > 0 || isset($missingById[$id]) || $result === 'unknown_rs_status' || $linkError !== '';
                if ($id === $only) {
                    $counts['target_needs_review'] = (int) $needsReview;
                }
                $review += (int) $needsReview;
                $counts[$result] = ($counts[$result] ?? 0) + 1;
                self::line($resources, [$id, $current['status'] ?? '', $current['filename'] ?? '', $n, $verified,
                    $matching, $different, $missingById[$id] ?? 0, $result, (int) $needsReview, $linkError]);
            }
            foreach ($files as $file) {
                if (!fflush($file)) {
                    throw new \RuntimeException('Cannot finish report.');
                }
            }
        } finally {
            foreach ($files as $file) {
                fclose($file);
            }
        }
        foreach ($paths as $path) {
            ArchiveJournal::publish("$j->dir/$path");
        }
        return ['resources' => count($s->resources), 'archive_versions' => count($s->assets),
            'outside_snapshot' => $s->outside, 'verified_versions' => $verifiedCount, 'downloaded_bytes' => $bytes,
            'added_tiff_checksums' => count($patch), 'possible_local_replacements' => $previews,
            'unverified_receipts' => $unverified, 'resources_for_review' => $review] + $counts;
    }
}

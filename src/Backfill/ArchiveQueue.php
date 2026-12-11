<?php

declare(strict_types=1);

namespace App\Backfill;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Only the remote preparation jobs overlap. Each local download is measured and discarded before the next. */
#[Exclude]
final class ArchiveQueue
{
    private array $checked = [];
    private int $failures = 0;
    public bool $hadProblems = false;

    public function __construct(
        private readonly ArchiveSnapshot $snapshot,
        private readonly ArchiveJournal $journal,
        private readonly ArchiveSource $source,
        private readonly \Closure $log,
        private readonly int $pollSeconds = 15,
    ) {}

    public function run(int $parallel, int $limit, ?int $only, bool $retryInvalid, bool $measureUnmatched = false): void
    {
        $journal = $this->journal;
        $pending = $new = $retry = [];
        foreach ($this->snapshot->assets as $key => $asset) {
            $id = $asset['id'];
            if (($only !== null && $only !== $id) || !$this->snapshot->canMeasure($asset, $measureUnmatched)) {
                continue;
            }
            if (isset($journal->jobs[$key]) && !isset($journal->errors[$key])) {
                $pending[] = $key;
            } elseif (isset($journal->results[$key])) {
                $this->checkOriginal($id);
                if ($retryInvalid && ArchiveReport::invalidDownload($asset, $journal->results[$key]) !== '') {
                    $retry[] = $key;
                }
            } elseif (isset($journal->errors[$key])) {
                $retry[] = $key;
            } else {
                $new[] = $key;
            }
        }
        $todo = array_slice(array_merge($pending, $new, $retry), 0, $limit);
        $total = count($todo);
        ($this->log)("$total archive exports selected, including " . min($total, count($pending)) . ' existing jobs.', true);
        $active = [];
        $next = $finished = 0;
        $lastUpdate = time();
        while ($active || $next < $total) {
            while (count($active) < $parallel && $next < $total) {
                $active[$todo[$next++]] = ['poll' => 0, 'started' => time(), 'renewed' => false];
            }
            foreach ($active as $key => $state) {
                if ($state['poll'] > time()) {
                    continue;
                }
                $asset = $this->snapshot->assets[$key];
                $id = $asset['id'];
                $label = "Resource $id / {$asset['collection']} / {$asset['asset']}";
                $previous = $journal->jobs[$key] ?? null;
                try {
                    if (time() - $state['started'] > 43200) {
                        throw new ArchiveFailure('export_still_waiting');
                    }
                    if ($previous === null) {
                        ($this->log)("$label requesting export", false);
                    }
                    $job = $this->source->job($asset['collection'], $asset['media'], $previous);
                    if ($previous !== $job['id']) {
                        $journal->record('job', $key, $job['id']);
                    }
                    if (in_array($job['status'], ['Waiting', 'InProgress', 'Pending', 'Queued'], true)) {
                        $active[$key]['poll'] = time() + $this->pollSeconds;
                        continue;
                    }
                    if ($job['status'] !== 'Completed') {
                        $journal->record('job', $key, null);
                        if ($job['status'] === 'Expired' && !$state['renewed']) {
                            $active[$key]['renewed'] = true;
                            continue;
                        }
                        throw new ArchiveFailure('export_failed_or_expired');
                    }
                    if (!is_string($job['url'] ?? null) || $job['url'] === '') {
                        throw new ArchiveFailure('missing_download_url');
                    }
                    ($this->log)("$label downloading original", false);
                    try {
                        $result = $this->source->download($job['url']);
                    } catch (ArchiveFailure $e) {
                        if (in_array($e->getMessage(), ['download_http_403', 'download_http_404', 'download_http_410'], true)) {
                            $journal->record('job', $key, null);
                            if (!$state['renewed']) {
                                $active[$key]['renewed'] = true;
                                continue;
                            }
                        }
                        throw $e;
                    }
                    $result['export'] = ['job_id' => $job['id'], 'status' => $job['status'], 'details' => $job['details'] ?? []];
                    $journal->record('result', $key, $result);
                    $problem = ArchiveReport::invalidDownload($asset, $result);
                    if ($problem !== '') {
                        ($this->log)("$label $problem", true);
                        ++$this->failures;
                    } else {
                        $this->failures = 0;
                    }
                    $this->checkOriginal($id);
                    $receiptIssue = $this->snapshot->issue($asset);
                    $verified = $problem === '' && $receiptIssue === '';
                    $comparison = ArchiveReport::compare($this->snapshot, $journal, $id, $result, $verified);
                    if (!$verified || !in_array($comparison, ['same_file', 'same_image', 'not_retained'], true)) {
                        $this->hadProblems = true;
                    }
                    if ($receiptIssue !== '') {
                        ($this->log)("$label measurement saved for manual review ($receiptIssue).");
                    }
                    ($this->log)("$label $comparison ({$result['kind']}, {$result['bytes']} bytes)", $comparison === 'different_image');
                } catch (ArchiveFailure $e) {
                    $this->hadProblems = true;
                    $journal->record('error', $key, $e->getMessage());
                    ($this->log)("$label {$e->getMessage()} (retry on resume)", true);
                    ++$this->failures;
                }
                unset($active[$key]);
                ++$finished;
                if ($finished === 1 || $finished % 25 === 0 || $finished === $total) {
                    ($this->log)("$finished/$total processed this run. " . count($journal->results) . " downloads recorded overall. Last resource $id.", true);
                    $lastUpdate = time();
                }
                if ($this->failures >= 5) {
                    throw new \RuntimeException('Stopped after five consecutive unsuccessful archive checks. Progress saved.');
                }
            }
            if ($active && (count($active) === $parallel || $next >= $total)) {
                if (time() - $lastUpdate >= 60) {
                    ($this->log)("$finished/$total processed this run. Waiting for " . count($active) . ' exports.', true);
                    $lastUpdate = time();
                }
                $wait = min(array_column($active, 'poll')) - time();
                if ($wait > 0) {
                    sleep($wait);
                }
            }
        }
    }

    private function checkOriginal(int $id): void
    {
        if (isset($this->checked[$id]) || $this->snapshot->original($id, $this->journal) !== null) {
            return;
        }
        $this->checked[$id] = true;
        try {
            if ($this->snapshot->resources[$id] === null) {
                $fields = $this->source->current($id);
                $this->journal->record('fields', $id, $fields);
                $this->snapshot->setCurrent($id, $fields);
            }
            if (!$this->snapshot->kept($id)) {
                return;
            }
            ($this->log)("Resource $id reading retained ResourceSpace original", false);
            $original = $this->source->original($id, $this->snapshot->resources[$id]);
            if ($original['image'] === null && $original['kind'] !== 'other') {
                throw new ArchiveFailure('rs_image_unreadable');
            }
            $this->journal->record('rs', $id, $original);
        } catch (ArchiveFailure $e) {
            $this->hadProblems = true;
            $this->journal->record('error', "rs-$id", $e->getMessage());
            ($this->log)("Resource $id {$e->getMessage()}", true);
        }
    }
}

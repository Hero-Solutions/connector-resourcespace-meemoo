<?php

declare(strict_types=1);

namespace App\Command;

use App\Backfill\ChecksumTsv;
use App\Backfill\OffloadHistory;
use App\Entity\FileChecksum;
use App\ResourceSpace\ResourceSpace;
use App\Util\TiffImageChecksum;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

#[AsCommand(name: 'app:backfill-offload-metadata', description: 'Enrich a historical checksum TSV from ResourceSpace. Results are local files only.')]
final class BackfillOffloadMetadataCommand extends Command
{
    private const DETAIL = OutputInterface::VERBOSITY_VERBOSE | OutputInterface::OUTPUT_RAW;

    public function __construct(private ResourceSpace $rs, private ParameterBagInterface $params)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('input', InputArgument::REQUIRED, 'The six-column file_checksums TSV')
            ->addArgument('directory', InputArgument::REQUIRED, 'Dedicated result directory. Use the same directory to resume.')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum number of resources to check in this run')
            ->addOption('resource-id', null, InputOption::VALUE_REQUIRED, 'Only check this resource');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        foreach (['limit', 'resource-id'] as $name) {
            $option = $input->getOption($name);
            if ($option !== null && (!ctype_digit((string) $option) || (int) $option < 1)) {
                $output->writeln("<error>--$name must be a positive integer.</error>");
                return Command::INVALID;
            }
        }
        $directory = $input->getArgument('directory');
        $limit = $input->getOption('limit') ?? PHP_INT_MAX;
        $only = $input->getOption('resource-id');
        $attempted = $unmatched = $errors = $consecutiveErrors = 0;
        $calculated = $tsvTimes = $tsvImages = 0;
        try {
            $work = new ChecksumTsv($input->getArgument('input'), $directory);
            $total = $work->totalCount();
            $previouslyDone = $work->completedCount();
            try {
                foreach ($work->remaining($only !== null ? (int) $only : null) as $id => $rows) {
                    if ($attempted >= $limit) {
                        break;
                    }
                    $eligible = array_filter($rows, static fn ($row) => $row['state'] !== FileChecksum::REPLACEMENT);
                    $needsTime = in_array('NULL', array_column($eligible, 'time'), true);
                    $needsImage = in_array('NULL', array_column($eligible, 'image'), true);
                    if (!$needsTime && !$needsImage) {
                        continue;
                    }
                    ++$attempted;
                    $position = $previouslyDone + $attempted;
                    $output->writeln(gmdate('Y-m-d H:i:s') . " UTC [$position/$total] Resource $id", self::DETAIL);
                    $entry = $this->inspect($id, $rows, $needsTime, $needsImage, $directory, $output);
                    $work->record($entry);
                    $tsvTimes += count(array_column($entry['changes'], 'time'));
                    $tsvImages += count(array_column($entry['changes'], 'image'));
                    if (isset($entry['image']['tiff_image_md5_v1'])) {
                        ++$calculated;
                    }
                    $fileMd5 = $entry['image']['md5'] ?? null;
                    $unmatchedFile = $fileMd5 !== null && !isset($eligible[$fileMd5]);
                    if ($unmatchedFile) {
                        ++$unmatched;
                    }
                    if ($output->isVerbose()) {
                        $this->reportFindings($output, $entry, $eligible, $unmatchedFile);
                    }
                    if (isset($entry['retry'])) {
                        ++$errors;
                        ++$consecutiveErrors;
                        $output->writeln("Resource $id: " . $entry['retry'] . ' Will retry on the next run.');
                    } else {
                        $consecutiveErrors = 0;
                    }
                    if ($attempted === 1 || $attempted % 25 === 0) {
                        $output->writeln("{$work->completedCount()}/$total complete, last ID $id. "
                            . "This run | Image checksums saved in JSONL $calculated "
                            . "| New TSV image checksums $tsvImages | New TSV offload times $tsvTimes");
                    }
                    if ($consecutiveErrors === 3) {
                        $output->writeln('Stopped after three consecutive read failures.');
                        break;
                    }
                }
            } finally {
                $work->publish();
            }
        } catch (\Exception $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }
        $output->writeln([
            "{$work->completedCount()}/$total resources complete overall.",
            'This run',
            "  Resources checked                $attempted",
            "  Image checksums saved in JSONL    $calculated",
            "  Image checksums added to TSV      $tsvImages",
            "  Offload times added to TSV        $tsvTimes",
            "  Files with an unmatched MD5       $unmatched",
            "  Read failures                     $errors",
            "Results in $directory/resourcespace.jsonl and $directory/file_checksums.tsv",
        ], OutputInterface::OUTPUT_RAW);
        return $errors ? Command::FAILURE : Command::SUCCESS;
    }

    private function inspect(
        int $id,
        array $rows,
        bool $needsTime,
        bool $needsImage,
        string $directory,
        OutputInterface $output
    ): array {
        $entry = ['resource_id' => $id, 'changes' => []];
        $raw = @$this->rs->getRawResourceFieldData($id, $failed);
        if ($failed) {
            return $entry + ['retry' => 'Could not read the ResourceSpace fields.'];
        }
        if (!$raw) {
            return $entry + ['note' => 'ResourceSpace returned no resource.'];
        }
        $statusField = $this->params->get('offload_status_field');
        $values = $statusField['values'];
        $names = ['time' => $this->params->get('resourcespace_metadata_fields')['offload_timestamp_resource'],
            'md5' => 'md5checksum', 'status' => $statusField['key'], 'filename' => 'originalfilename'];
        $current = $entry['current'] = $this->currentFields($raw, $names);
        $filename = (string) $current['filename'];
        $output->writeln("  File $filename ({$current['status']})", self::DETAIL);
        $replacement = $this->rs->isReplacementFilename($id, $filename);
        $storedMd5 = OffloadHistory::md5($current['md5']);
        $keepOriginal = $current['status'] === $values['offloaded_but_keep_original'] && !$replacement;
        if ($needsTime) {
            $output->writeln('  Reading offload history...', self::DETAIL);
            $log = @$this->rs->getResourceLog($id, $failed);
            if ($failed || $log === null) {
                $entry['retry'] = 'Could not read the ResourceSpace history.';
            } else {
                $entry['history'] = OffloadHistory::edits($log, $raw, $names, $this->params->get('resourcespace_api')['username']);
                $times = OffloadHistory::uploadTimes($entry['history'], $rows, $replacement ? $storedMd5 : null,
                    [$values['offload_pending'], $values['offload_pending_but_keep_original']]);
                if ($keepOriginal && count($rows) === 1 && $storedMd5 !== null && isset($rows[$storedMd5])
                    && $rows[$storedMd5]['state'] !== FileChecksum::REPLACEMENT) {
                    $time = OffloadHistory::singleKeptTime($entry['history'], $current['time']);
                    if ($time !== null) {
                        $times[$storedMd5] ??= $time;
                    }
                }
                foreach ($times as $md5 => $time) {
                    if ($rows[$md5]['time'] === 'NULL') {
                        $entry['changes'][$md5]['time'] = $time;
                    }
                }
                // The live offload may have changed the current values between the two API reads.
                if ($entry['changes']) {
                    $again = @$this->rs->getRawResourceFieldData($id, $failed);
                    if ($failed || !$again || $this->currentFields($again, $names) !== $current) {
                        $entry['changes'] = [];
                        $entry['retry'] = 'The ResourceSpace fields changed or could not be rechecked.';
                        return $entry;
                    }
                }
            }
        }
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (!$needsImage) {
            $output->writeln('  Image checksum already in TSV.', self::DETAIL);
            return $entry;
        }
        if (!$keepOriginal || !in_array($extension, ['tif', 'tiff'], true)) {
            $output->writeln('  Skipping image checksum. Only retained TIFF originals qualify.', self::DETAIL);
            return $entry;
        }

        TiffImageChecksum::checkRequirements();
        $path = $directory . '/original.tif.part';
        try {
            $output->writeln('  Downloading original TIFF...', self::DETAIL);
            $url = @$this->rs->getResourceUrl($id, $extension);
            if (!is_string($url) || $url === '' || !@$this->rs->downloadFileVerified($url, $path) || !($md5 = md5_file($path))) {
                $entry['retry'] = 'Could not read the complete original TIFF.';
                return $entry;
            }
            $entry['image'] = ['md5' => $md5];
            $output->writeln('  Calculating image checksum...', self::DETAIL);
            try {
                $image = TiffImageChecksum::calculate($path);
            } catch (\ImagickException | \UnexpectedValueException $e) {
                $entry['image']['note'] = $e->getMessage();
                return $entry;
            }
            // Keep the measured pair even when a credit edit has changed the downloaded file.
            // Only an exact full-file match ties these pixels to a specific historical receipt.
            $entry['image']['tiff_image_md5_v1'] = $image;
            if (isset($rows[$md5]) && $rows[$md5]['state'] !== FileChecksum::REPLACEMENT && $rows[$md5]['image'] === 'NULL') {
                $entry['changes'][$md5]['image'] = $image;
            }
        } finally {
            if (is_file($path) && !unlink($path)) {
                throw new \RuntimeException("Could not remove the temporary TIFF for resource $id.");
            }
        }
        return $entry;
    }

    private function reportFindings(OutputInterface $output, array $entry, array $eligible, bool $unmatchedFile): void
    {
        if (isset($entry['note'])) {
            $output->writeln('  ' . $entry['note'], self::DETAIL);
            return;
        }

        $candidates = [$entry['current']['time'] ?? null];
        foreach ($entry['history'] ?? [] as $edit) {
            if ($edit['field'] === 'time') {
                $candidates[] = $edit['before'];
                $candidates[] = $edit['after'];
            }
        }
        $candidates = array_unique(array_filter($candidates));
        if (!$candidates && isset($entry['history'])) {
            $output->writeln('  No offload time found in ResourceSpace.', self::DETAIL);
        }
        $knownTimes = array_column($eligible, 'time');
        $addedTimes = array_column($entry['changes'], 'time');
        foreach ($candidates as $value) {
            $time = OffloadHistory::uploadTime($value);
            if (in_array($time, $addedTimes, true)) {
                continue;
            }
            if ($time !== null && in_array((string) $time, $knownTimes, true)) {
                $output->writeln("  Offload time $value (already in TSV)", self::DETAIL);
            } else {
                $output->writeln("  Possible offload time $value (JSONL only)", self::DETAIL);
            }
        }
        foreach ($entry['changes'] as $md5 => $patch) {
            if (isset($patch['time'])) {
                $time = gmdate('Y-m-d\TH:i:s\Z', $patch['time']);
                $output->writeln("  Offload time $time (added to TSV for file MD5 $md5)", self::DETAIL);
            }
        }

        $image = $entry['image'] ?? null;
        if (isset($image['note'])) {
            $output->writeln('  Could not calculate image checksum. ' . $image['note'], self::DETAIL);
        } elseif (isset($image['tiff_image_md5_v1'])) {
            $md5 = $image['md5'];
            if ($unmatchedFile) {
                $result = "JSONL only, file MD5 $md5 differs from previous uploads";
            } elseif (isset($entry['changes'][$md5]['image'])) {
                $result = 'saved in JSONL and added to TSV';
            } else {
                $result = 'saved in JSONL, TSV already has a checksum';
            }
            $output->writeln("  Image checksum {$image['tiff_image_md5_v1']} ($result)", self::DETAIL);
        }
    }

    private function currentFields(array $raw, array $names): array
    {
        $fields = $this->rs->getResourceFieldDataAsAssocArray($raw);
        $current = [];
        foreach ($names as $key => $name) {
            $current[$key] = $fields[$name] ?? null;
        }
        return $current;
    }
}

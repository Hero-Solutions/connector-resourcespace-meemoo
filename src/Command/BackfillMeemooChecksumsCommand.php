<?php

declare(strict_types=1);

namespace App\Command;

use App\Backfill\ArchiveFailure;
use App\Backfill\ArchiveInventory;
use App\Backfill\ArchiveJournal;
use App\Backfill\ArchiveQueue;
use App\Backfill\ArchiveReport;
use App\Backfill\ArchiveSnapshot;
use App\Backfill\MeemooArchiveSource;
use App\ResourceSpace\ResourceSpace;
use App\Util\OAuthRefreshingCurlAdapter;
use App\Util\RestApi;
use Phpoaipmh\Client;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

#[AsCommand(name: 'app:backfill-meemoo-checksums', description: 'Measure archived originals and compare retained ResourceSpace images. Writes local reports only.')]
final class BackfillMeemooChecksumsCommand extends Command
{
    public function __construct(private readonly ParameterBagInterface $params, private readonly ResourceSpace $rs)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('input', InputArgument::REQUIRED, 'Directory containing file_checksums.tsv and resourcespace.jsonl')
            ->addArgument('directory', InputArgument::REQUIRED, 'Separate private results directory. Reuse it to resume.')
            ->addOption('via-resourcespace', null, InputOption::VALUE_NONE, 'Look up only archive records linked from the input resources, without listing whole collections')
            ->addOption('measure-unmatched', null, InputOption::VALUE_NONE, 'With --via-resourcespace, also measure confirmed linked versions whose preservation MD5 is missing or unknown, for manual review')
            ->addOption('inventory-only', null, InputOption::VALUE_NONE, 'Build the OAI inventory without requesting exports')
            ->addOption('report-only', null, InputOption::VALUE_NONE, 'Rebuild reports from the saved inventory and journal')
            ->addOption('reuse', null, InputOption::VALUE_REQUIRED, 'Reuse verified measurements from an earlier trusted meemoo.jsonl report')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum archive versions to attempt this run')
            ->addOption('resource-id', null, InputOption::VALUE_REQUIRED, 'Only process this resource. With --via-resourcespace this also limits discovery.')
            ->addOption('jobs', null, InputOption::VALUE_REQUIRED, 'Simultaneous export preparations, with one local download at a time', '4')
            ->addOption('refresh-rs', null, InputOption::VALUE_NONE, 'Remeasure retained originals once in this directory instead of using the input measurements')
            ->addOption('retry-invalid', null, InputOption::VALUE_NONE, 'Also re-export incorrect or unreadable downloads');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $linked = $input->getOption('via-resourcespace');
        $measureUnmatched = $input->getOption('measure-unmatched');
        if ($measureUnmatched && !$linked) {
            $output->writeln('--measure-unmatched requires --via-resourcespace.');
            return Command::INVALID;
        }
        foreach (['limit', 'resource-id', 'jobs'] as $name) {
            $value = $input->getOption($name);
            if ($value !== null && (!ctype_digit((string) $value) || (int) $value < 1)) {
                $output->writeln("--$name must be a positive integer.");
                return Command::INVALID;
            }
        }
        $log = static function (string $message, bool $always = true) use ($output): void {
            if ($always || $output->isVerbose()) {
                $output->writeln(gmdate('Y-m-d H:i:s') . " UTC $message", OutputInterface::OUTPUT_RAW);
            }
        };
        $oldMask = umask(0077);
        try {
            $in = realpath($input->getArgument('input'));
            $out = $input->getArgument('directory');
            if (!$in || !is_file("$in/file_checksums.tsv") || !is_file("$in/resourcespace.jsonl") || realpath($out) === $in) {
                throw new \RuntimeException('Supply the ResourceSpace backfill directory and a separate results directory.');
            }
            $collections = $this->params->get('collections');
            $config = $this->params->get('oai_pmh_api');
            $status = $this->params->get('offload_status_field');
            // Preserve the fingerprint used by existing progress journals.
            $fingerprint = hash('sha256', serialize([hash_file('sha256', "$in/file_checksums.tsv"),
                hash_file('sha256', "$in/resourcespace.jsonl"), array_values($collections), $config, $this->params->get('all_image_types')]));
            if ($linked) {
                $linkField = $this->params->get('resourcespace_metadata_fields')['meemoo_asset_url'];
                $fingerprint = hash('sha256', 'linked:' . $linkField . ':' . $fingerprint);
            }
            $journal = new ArchiveJournal($out, $fingerprint);
            if ($input->getOption('refresh-rs') && !$journal->refresh) {
                $journal->record('refresh', 0, true);
            }
            $snapshot = new ArchiveSnapshot($in, $this->rs->isReplacementFilename(...), $journal->refresh);
            $only = $input->getOption('resource-id') === null ? null : (int) $input->getOption('resource-id');
            if ($only !== null && !array_key_exists($only, $snapshot->resources)) {
                throw new \RuntimeException('Requested resource is outside the input TSV.');
            }
            $index = "$out/inventory.jsonl";
            $ca = $this->params->get('override_certificate_authority') ? $this->params->get('ssl_certificate_authority_file') : null;
            $api = new RestApi($this->params, 120);
            $source = new MeemooArchiveSource($api, $this->rs, $status['key'], $out . '/original.part', $ca);
            if (!is_file($index) || $linked) {
                if ($input->getOption('report-only') && !$linked) {
                    throw new \RuntimeException('Finish the archive inventory before rebuilding reports.');
                }
                $inventory = new ArchiveInventory($config, $out, $journal->cutoff, $log, $snapshot);
                $clients = [];
                foreach ($collections['values'] as $collection) {
                    $options = [CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => 120];
                    if ($ca !== null) {
                        $options[CURLOPT_CAINFO] = $ca;
                    }
                    $clients[$collection] = new Client($config['url'], new OAuthRefreshingCurlAdapter($api, $collection, $options));
                }
                $file = ArchiveJournal::open("$index.part", 'wb');
                try {
                    if ($linked) {
                        $records = $input->getOption('report-only')
                            ? ArchiveInventory::savedLinks($journal)
                            : $inventory->linked($journal, $clients, fn (int $id) => $source->links($id, $linkField), $only);
                        foreach ($records as $record) {
                            ArchiveJournal::put($file, json_encode($record, JSON_THROW_ON_ERROR) . "\n");
                        }
                    } else {
                        foreach ($clients as $collection => $client) {
                            foreach ($inventory->collect((string) $collection, $client) as $record) {
                                ArchiveJournal::put($file, json_encode($record, JSON_THROW_ON_ERROR) . "\n");
                            }
                        }
                    }
                    if (!fflush($file)) {
                        throw new \RuntimeException('Could not save inventory.');
                    }
                } finally {
                    fclose($file);
                }
                ArchiveJournal::publish($index);
            }
            $snapshot->loadInventory($index);
            foreach ($journal->fields as $id => $fields) {
                $snapshot->setCurrent($id, $fields);
            }
            $eligible = count(array_filter($snapshot->assets, static fn ($asset) => $snapshot->canMeasure($asset, $measureUnmatched)));
            $log(count($snapshot->assets) . " archive versions for input resources, $eligible eligible for export.");
            if ($input->getOption('reuse') !== null) {
                $log($journal->reuse($input->getOption('reuse'), $snapshot) . ' verified archive measurements reused.');
            }
            try {
                if (!$input->getOption('inventory-only') && !$input->getOption('report-only')) {
                    MeemooArchiveSource::checkWorker();
                    $queue = new ArchiveQueue($snapshot, $journal, $source, $log);
                    $queue->run((int) $input->getOption('jobs'), (int) ($input->getOption('limit') ?? PHP_INT_MAX),
                        $only, $input->getOption('retry-invalid'), $measureUnmatched);
                }
            } finally {
                $summary = ArchiveReport::save($snapshot, $journal, $only);
                foreach ($summary as $name => $count) {
                    $output->writeln(sprintf('  %-30s %d', $name, $count));
                }
                $log("Reports in $out. Review resources.tsv and comparison.tsv before using file_checksums.tsv.");
            }
            if (!$snapshot->assets) {
                throw new \RuntimeException('No archive records matched. Check resources.tsv, collection access and OAI fields.');
            }
            if ($input->getOption('inventory-only') && $linked) {
                $incomplete = $only !== null ? ($journal->linked[$only] ?? 'not_checked') !== ''
                    : count($journal->linked) !== count($snapshot->resources) || array_filter($journal->linked);
                return $incomplete ? Command::FAILURE : Command::SUCCESS;
            }
            if ($input->getOption('inventory-only') || $input->getOption('report-only')) {
                return Command::SUCCESS;
            }
            if ($only !== null || $input->getOption('limit') !== null) {
                $log('Limited run. The reports include the entire snapshot and can contain unprocessed records.');
                if ($only !== null && !in_array($only, array_column($snapshot->assets, 'id'), true)) {
                    throw new \RuntimeException('No archive record for the requested resource.');
                }
                return $queue->hadProblems || !empty($summary['target_needs_review']) ? Command::FAILURE : Command::SUCCESS;
            }
            return $summary['resources_for_review'] ? Command::FAILURE : Command::SUCCESS;
        } catch (\Throwable $e) {
            // Untrusted exception messages can contain signed links, API response bodies or authentication details.
            $message = $e instanceof ArchiveFailure || $e::class === \RuntimeException::class
                ? $e->getMessage() : sprintf('Archive check interrupted (%s, code %d, %s:%d).',
                    $e::class, (int) $e->getCode(), basename($e->getFile()), $e->getLine());
            $log($message);
            return Command::FAILURE;
        } finally {
            umask($oldMask);
        }
    }
}

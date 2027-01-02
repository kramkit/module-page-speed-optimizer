<?php

declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Console;

use KramKit\PageSpeedOptimizer\Model\Audit\History;
use KramKit\PageSpeedOptimizer\Model\Release\Revisions;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class AuditCommand extends Command
{
    public function __construct(private History $history, private Revisions $revisions)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:speed:audit')->setDescription('Import and evaluate a local Lighthouse JSON report')
            ->addOption('file', null, InputOption::VALUE_REQUIRED, 'Path to local Lighthouse JSON')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Magento store ID')
            ->addOption('ci', null, InputOption::VALUE_NONE, 'Return failure for a failed audit or release review')
            ->addOption('review-release', null, InputOption::VALUE_NONE, 'Submit this trusted report to an active release watch')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Output the stored audit as JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $store = (string)$input->getOption('store');
        $file = (string)$input->getOption('file');
        if (!ctype_digit($store) || (int)$store <= 0 || ($file === '') || !stream_is_local($file) || !is_file($file) || !is_readable($file)) {
            $output->writeln('<error>Provide a readable local --file and a positive --store.</error>');
            return Command::FAILURE;
        }
        try {
            $size = filesize($file);
            if ($size === false || $size > History::MAX_JSON_BYTES) {
                throw new \InvalidArgumentException('Report exceeds the 8 MiB limit.');
            }
            $json = @file_get_contents($file, false, null, 0, History::MAX_JSON_BYTES + 1);
            if ($json === false) {
                throw new \RuntimeException('Unable to read Lighthouse report.');
            }
            $record = $this->history->import($json, (int)$store);
        } catch (\Throwable) {
            $output->writeln('<error>Unable to import Lighthouse report. Check the file format and size.</error>');
            return Command::FAILURE;
        }

        $status = null;
        if ($input->getOption('review-release')) {
            try {
                $record['release_review'] = $this->revisions->reviewResult((int)$store, $record);
            } catch (\Throwable) {
                $record['release_review'] = [
                    'status' => 'error', 'revision_id' => null, 'recovery_id' => null, 'guard' => null
                ];
            }
            $status = $record['release_review']['status'];
        }

        if ($input->getOption('json')) {
            $output->writeln(json_encode($record, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
        } else {
            $safePath = str_replace(['<', '>', "\x1B"], ['[', ']', ''], $record['path']);
            $output->writeln(sprintf('Audit stored for %s (%s).', $safePath, $record['device']));
            foreach ($record['metrics'] as $name => $value) {
                $delta = $record['regressions'][$name];
                $output->writeln(sprintf('%s %s | budget %s | %s', $name, $value, $record['budgets'][$name],
                    $delta === null ? 'baseline' : 'regression ' . $delta . '%'));
            }
            $output->writeln('Budget status: ' . ($record['passed'] ? 'passed' : 'failed'));
            if ($status === 'error') {
                $output->writeln('<error>Report saved. Release review failed. Check the latest settings and deployment locks.</error>');
            } elseif ($status !== null) {
                $output->writeln('Release review: ' . str_replace('_', ' ', $status));
                if ($status === 'observed' && !empty($record['release_review']['guard']['failed'])) {
                    $output->writeln('Pinned baseline regression. Submit a fresh matching report to confirm or clear it.');
                }
            }
        }
        $failedReview = in_array($status, ['rolled_back', 'stale', 'unavailable'], true)
            || ($status === 'observed' && !empty($record['release_review']['guard']['failed']));
        return $status === 'error' || ($input->getOption('ci') && (!$record['passed'] || $failedReview))
            ? Command::FAILURE : Command::SUCCESS;
    }
}

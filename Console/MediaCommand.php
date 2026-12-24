<?php

declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Console;

use KramKit\PageSpeedOptimizer\Model\Config;
use KramKit\PageSpeedOptimizer\Model\Media\Batch;
use KramKit\PageSpeedOptimizer\Model\Media\Cleanup;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class MediaCommand extends Command
{
    public function __construct(
        private readonly Batch $batch,
        private readonly Cleanup $cleanup,
        private readonly Config $config,
        private readonly StoreManagerInterface $stores
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:speed:media')
            ->setDescription('Build or inspect optimized storefront media.')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store view ID or code.')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum eligible images to process (1–100).')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Measure a batch without publishing or advancing it.')
            ->addOption('cleanup', null, InputOption::VALUE_NONE, 'Reclaim stale generated files after a seven-day grace period.')
            ->addOption('status', null, InputOption::VALUE_NONE, 'Show the last batch for the store view.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $storeOption = $input->getOption('store');
            $store = $storeOption === null ? $this->stores->getDefaultStoreView() : $this->stores->getStore($storeOption);
        } catch (NoSuchEntityException $exception) {
            $output->writeln('<error>' . OutputFormatter::escape($exception->getMessage()) . '</error>');
            return self::INVALID;
        }
        if (!$store || !(int) $store->getId()) {
            $output->writeln('<error>Select a storefront store view using --store.</error>');
            return self::INVALID;
        }
        $storeId = (int) $store->getId();

        $limit = $input->getOption('limit');
        if ($limit !== null && (!ctype_digit($limit) || (int) $limit < 1 || (int) $limit > 100)) {
            $output->writeln('<error>Use a --limit value from 1 to 100.</error>');
            return self::INVALID;
        }

        if ($input->getOption('cleanup') && $input->getOption('status')) {
            $output->writeln('<error>Choose either --cleanup or --status.</error>');
            return self::INVALID;
        }
        if ($input->getOption('cleanup')) {
            $stats = $this->cleanup->run($limit === null ? 100 : (int) $limit, (bool) $input->getOption('dry-run'));
        } elseif ($input->getOption('status')) {
            $stats = $this->batch->status($storeId);
        } else {
            $limit = $limit === null ? ((int) $this->config->value('media/limit', $storeId) ?: 20) : (int) $limit;
            $stats = $this->batch->run($storeId, $limit, (bool) $input->getOption('dry-run'));
        }

        $table = new Table($output);
        $table->setHeaders(['Metric', 'Value']);
        foreach ($stats as $name => $value) {
            $table->addRow([ucfirst(str_replace('_', ' ', $name)), $value]);
        }
        $table->render();

        $available = $stats['available'] ?? 1;
        if (!$available) {
            $output->writeln('<error>The GD imaging extension is unavailable.</error>');
        } elseif ($stats['locked']) {
            $output->writeln('<comment>Another media batch holds the writer lock.</comment>');
        }
        return $stats['errors'] || !$available || $stats['locked'] ? self::FAILURE : self::SUCCESS;
    }
}

<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Console;

use KramKit\PageSpeedOptimizer\Model\Cache\Warmer;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class WarmCommand extends Command
{
    public function __construct(
        private readonly Warmer $warmer,
        private readonly StoreManagerInterface $stores
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:speed:warm')
            ->setDescription('Warm approved public storefront paths or show their last cache observation.')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store view ID or code.')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Further restrict the configured batch size (1–20).')
            ->addOption('status', null, InputOption::VALUE_NONE, 'Read saved observations without sending requests.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $option = $input->getOption('store');
        $limit = $input->getOption('limit');
        if ($limit !== null && (!ctype_digit($limit) || (int)$limit < 1 || (int)$limit > Warmer::MAX_REQUESTS)) {
            $output->writeln('<error>Use a --limit value from 1 to 20.</error>');
            return self::INVALID;
        }
        try {
            $store = $option === null ? $this->stores->getDefaultStoreView() : $this->stores->getStore($option);
        } catch (NoSuchEntityException) {
            $store = null;
        }
        if (!$store instanceof Store || !(int)$store->getId() || !$store->getIsActive()) {
            $output->writeln('<error>Select an active storefront store view using --store.</error>');
            return self::INVALID;
        }
        try {
            if ($input->getOption('status')) {
                $result = ['state' => 'saved', 'rows' => $this->warmer->status((int)$store->getId())];
            } else {
                $result = $this->warmer->run($store, $limit === null ? null : (int)$limit);
            }
        } catch (\Throwable) {
            $output->writeln('<error>Cache Center could not complete the request. Check the store configuration and cache service.</error>');
            return self::FAILURE;
        }
        $output->writeln('Batch state: ' . $result['state']);
        $table = new Table($output);
        $table->setHeaders(['Path', 'Attempt (UTC)', 'HTTP', 'Result', 'Cache headers', 'Compression']);
        $failed = !in_array($result['state'], ['saved', 'finished'], true);
        foreach ($result['rows'] as $path => $row) {
            $hints = [];
            foreach ($row['providers'] ?? [] as $provider => $observed) {
                $hints[] = $provider . ' ' . $observed;
            }
            $table->addRow([
                OutputFormatter::escape($path), isset($row['time']) ? gmdate('Y-m-d H:i:s', $row['time']) : '—',
                ($row['http'] ?? 0) ?: '—', $row['outcome'] ?? 'Pending', implode(', ', $hints) ?: 'Unknown',
                ($row['encoding'] ?? '') ?: '—'
            ]);
            if ($result['state'] !== 'saved' && ($row['outcome'] ?? '') !== 'html') {
                $failed = true;
            }
        }
        $table->render();
        return $failed ? self::FAILURE : self::SUCCESS;
    }
}

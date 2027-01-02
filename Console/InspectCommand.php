<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Console;

use KramKit\PageSpeedOptimizer\Model\Config;
use KramKit\PageSpeedOptimizer\Model\Config\Rules;
use KramKit\PageSpeedOptimizer\Model\Release\Profiles;
use KramKit\PageSpeedOptimizer\Model\Html\Optimizer;
use Magento\Store\Model\StoreManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class InspectCommand extends Command
{
    public function __construct(
        private readonly Config $config,
        private readonly StoreManagerInterface $stores,
        private readonly Optimizer $optimizer,
        private readonly Profiles $profiles
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:speed:inspect')
            ->setDescription('Preview a local HTML snapshot without changing the storefront')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store ID or code')
            ->addOption('file', null, InputOption::VALUE_REQUIRED, 'Path to a local HTML document')
            ->addOption('action', null, InputOption::VALUE_REQUIRED, 'Magento full action name', 'cms_index_index')
            ->addOption('path', null, InputOption::VALUE_REQUIRED, 'Original store path', '/')
            ->addOption('profile', null, InputOption::VALUE_REQUIRED, 'Temporary profile (safe, balanced, aggressive or adaptive)')
            ->addOption('runtime-url', null, InputOption::VALUE_REQUIRED, 'Root-relative or HTTPS delivery.js URL')
            ->addOption('html', null, InputOption::VALUE_NONE, 'Print HTML instead of a JSON summary');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $file = (string)$input->getOption('file');
            $action = (string)$input->getOption('action');
            $store = (string)$input->getOption('store');
            if (!$store || !$file || !stream_is_local($file) || !is_file($file) || !is_readable($file)
                || filesize($file) > Optimizer::MAX_BYTES) {
                throw new \InvalidArgumentException('Provide a store and a local HTML file up to 4 MiB.');
            }
            $storeId = (int)$this->stores->getStore($store)->getId();
            if (!$storeId || !$this->config->eligible($action, $storeId, (string)$input->getOption('path'))) {
                throw new \InvalidArgumentException('This page is excluded from optimization.');
            }
            $runtime = (string)$input->getOption('runtime-url');
            if ($runtime !== '' && !Rules::url($runtime)) {
                throw new \InvalidArgumentException('Use a root-relative or HTTPS delivery.js URL.');
            }
            $profile = (string)$input->getOption('profile');
            $settings = $profile === '' ? [] : $this->profiles->select($profile, []);
            $html = @file_get_contents($file, false, null, 0, Optimizer::MAX_BYTES + 1);
            if ($html === false || strlen($html) > Optimizer::MAX_BYTES) {
                throw new \InvalidArgumentException('Provide a store and a local HTML file up to 4 MiB.');
            }
            $pass = $this->config->preview($storeId, $settings, fn() => $this->optimizer->run(
                $html, $action, $storeId, $runtime
            ));
            if (!$pass['stats']) {
                throw new \UnexpectedValueException('Expected a complete HTML document.');
            }
            if ($input->getOption('html')) {
                $output->write($pass['html'], false, OutputInterface::OUTPUT_RAW);
            } else {
                $output->writeln(json_encode($pass['stats'], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            }
            return Command::SUCCESS;
        } catch (\Throwable $e) {
            $output->writeln($e->getMessage(), OutputInterface::OUTPUT_RAW);
            return Command::FAILURE;
        }
    }
}

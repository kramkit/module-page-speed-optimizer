<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Console;

use KramKit\PageSpeedOptimizer\Model\Asset\Builder;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class BuildCommand extends Command
{
    public function __construct(private readonly Builder $builder)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('kramkit:speed:build')
            ->setDescription('Build and publish approved storefront asset bundles')
            ->addOption('manifest', null, InputOption::VALUE_REQUIRED, 'Path to the bundle plan JSON file');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $manifest = $input->getOption('manifest');
        if (!is_string($manifest) || $manifest === '') {
            $output->writeln('Provide the bundle plan with --manifest.', OutputInterface::OUTPUT_RAW);
            return Command::INVALID;
        }
        try {
            $count = $this->builder->build($manifest);
        } catch (\Exception $error) {
            $output->writeln($error->getMessage(), OutputInterface::OUTPUT_RAW);
            return Command::FAILURE;
        }
        $output->writeln(sprintf('Published storefront bundle manifest with %d bundle definitions.', $count));
        return Command::SUCCESS;
    }
}

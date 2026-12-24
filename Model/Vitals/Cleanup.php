<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Vitals;

final class Cleanup
{
    public function __construct(private readonly Storage $storage)
    {
    }

    public function execute(): void
    {
        if ($this->storage->exists()) {
            $this->storage->prune();
        }
    }
}

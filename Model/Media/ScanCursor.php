<?php

declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Media;

use FilesystemIterator;
use RuntimeException;

class ScanCursor
{
    /** @var FilesystemIterator[] */
    private array $iterators = [];

    public function __construct(
        private readonly Paths $paths,
        private readonly array $folders,
        private int $nextRoot,
        private array $stack
    ) {
    }

    /**
     * Returns a candidate path, an empty string after visiting a directory or ineligible entry, or null at pass end.
     */
    public function step(): ?string
    {
        if ($this->stack === []) {
            if (!isset($this->folders[$this->nextRoot])) {
                return null;
            }
            $this->stack[] = ['folder' => $this->folders[$this->nextRoot++], 'offset' => 0];
            return '';
        }

        $level = count($this->stack) - 1;
        $cursor = $this->stack[$level];
        $iterator = $this->iterators[$level] ?? $this->open($cursor);
        if ($iterator === null || !$iterator->valid()) {
            unset($this->iterators[$level]);
            array_pop($this->stack);
            return '';
        }
        $this->iterators[$level] = $iterator;
        $name = $cursor['folder'] . '/' . $iterator->getFilename();
        $directory = !$iterator->isLink() && $iterator->isDir();
        $regular = !$directory && !$iterator->isLink() && $iterator->isFile();
        $iterator->next();
        $this->stack[$level]['offset']++;
        if (!Paths::validRelative($name)) {
            return '';
        }
        if ($directory) {
            $this->stack[] = ['folder' => $name, 'offset' => 0];
        }
        return $regular && preg_match('~\.(jpe?g|png|gif)$~iD', $name) ? $name : '';
    }

    public function snapshot(): array
    {
        return ['next_root' => $this->nextRoot, 'stack' => $this->stack];
    }

    private function open(array $cursor): ?FilesystemIterator
    {
        $path = $this->paths->sourceDirectory($cursor['folder']);
        if ($path === null) {
            return null;
        }
        try {
            $iterator = new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS);
            $iterator->seek($cursor['offset']);
            return $iterator;
        } catch (RuntimeException) {
            return null;
        }
    }
}

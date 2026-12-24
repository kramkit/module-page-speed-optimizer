<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Asset;

use Magento\Framework\Code\Minifier\Adapter\Css\CSSmin;
use Magento\Framework\Code\Minifier\Adapter\Js\JShrink;
use RuntimeException;

final class Builder
{
    public function __construct(
        private readonly Manifest $manifest,
        private readonly Storage $storage,
        private readonly FontDisplay $fontDisplay,
        private readonly CSSmin $cssMinifier,
        private readonly JShrink $jsMinifier
    ) {
    }

    /**
     * Publish immutable assets before activating the manifest. Each node must
     * complete its native static deployment before building.
     */
    public function build(string $planPath): int
    {
        $plan = $this->manifest->decode($this->storage->readPlan($planPath));
        $deployment = $this->storage->deployment();
        if (!$this->manifest->isDeployment($deployment)) {
            throw new RuntimeException('Run Magento static content deployment before building bundles.');
        }

        $built = ['version' => 1, 'deployment' => $deployment, 'routes' => []];
        $total = 0;
        foreach ($plan['routes'] as $key => $bundles) {
            [$storeId, $action] = explode(':', $key, 2);
            $route = ['store_id' => (int) $storeId, 'action' => $action, 'bundles' => []];
            foreach ($bundles as $bundle) {
                $bundle['output'] = $this->buildBundle($bundle);
                $route['bundles'][] = $bundle;
                $total++;
            }
            $built['routes'][] = $route;
        }
        $json = json_encode($built, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $this->manifest->decode($json, true);
        if ($deployment !== $this->storage->deployment()) {
            throw new RuntimeException('The static deployment version changed while building. Run the build again.');
        }
        $this->storage->publishPlan($json);
        return $total;
    }

    private function buildBundle(array $bundle): string
    {
        $css = $bundle['type'] === 'css';
        $combined = '';
        $multiple = count($bundle['assets']) > 1;
        foreach ($bundle['assets'] as $path) {
            $source = $this->storage->readInput($path);
            if ($source === '' || !preg_match('//u', $source) || str_starts_with($source, "\xEF\xBB\xBF")
                || str_contains($source, "\0") || preg_match('/sourceMappingURL\s*=/', $source)
                || ($css && preg_match('~@(?:import|charset|namespace)\b|@[a-z0-9_-]*\\\\~i', $source))
                || (!$css && (str_starts_with($source, '#!') || preg_match('/\bcurrentScript\b/', $source)))
                || (!$css && $multiple && preg_match('/["\']use strict["\']/', $source))
            ) {
                throw new RuntimeException('The asset contains syntax that cannot safely be combined or minified: ' . $path);
            }
            $strategy = $bundle['font_display'] ?? null;
            if ($strategy !== null) {
                $source = $this->addFontDisplay($source, $strategy, $path);
            }
            if ($bundle['minify']) {
                try {
                    $source = ($css ? $this->cssMinifier : $this->jsMinifier)->minify($source);
                } catch (\Exception $error) {
                    throw new RuntimeException('Could not minify the asset: ' . $path, 0, $error);
                }
                if (!is_string($source) || trim($source) === '') {
                    throw new RuntimeException('Minification produced no usable content: ' . $path);
                }
                if ($strategy !== null && $source !== $this->addFontDisplay($source, $strategy, $path)) {
                    throw new RuntimeException('Minification did not retain the font-display descriptors: ' . $path);
                }
            }
            if ($combined !== '') {
                $combined .= $css ? "\n" : "\n;\n";
            }
            $combined .= $source;
            if (strlen($combined) > Storage::MAX_ASSET_BYTES) {
                throw new RuntimeException('The generated bundle exceeds 8 MiB: ' . $path);
            }
        }
        $output = dirname($bundle['assets'][0]) . '/kramkit-pagespeed-'
            . hash('sha256', $combined) . '.' . $bundle['type'];
        $this->storage->publishAsset($output, $combined);
        return $output;
    }

    private function addFontDisplay(string $source, string $strategy, string $path): string
    {
        try {
            return $this->fontDisplay->apply($source, $strategy);
        } catch (\UnexpectedValueException $error) {
            throw new RuntimeException($error->getMessage() . ' File: ' . $path, 0, $error);
        }
    }
}

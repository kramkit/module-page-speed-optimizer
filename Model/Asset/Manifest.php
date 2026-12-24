<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Asset;

use UnexpectedValueException;

final class Manifest
{
    public const MAX_BYTES = 262144;

    public function decode(string $json, bool $built = false): array
    {
        if (strlen($json) > self::MAX_BYTES) {
            throw new UnexpectedValueException('The bundle manifest exceeds 256 KiB.');
        }
        $manifest = json_decode($json, false, 16, JSON_THROW_ON_ERROR);
        $keys = $built ? ['version', 'deployment', 'routes'] : ['version', 'routes'];
        if (!$this->hasKeys($manifest, $keys) || $manifest->version !== 1
            || !$this->isList($manifest->routes, 128, 0)
            || ($built && !$this->isDeployment($manifest->deployment))
        ) {
            throw new UnexpectedValueException('Invalid bundle manifest version, deployment, or route list.');
        }

        $routes = [];
        foreach ($manifest->routes as $route) {
            if (!$this->hasKeys($route, ['store_id', 'action', 'bundles'])
                || !is_int($route->store_id) || $route->store_id <= 0
                || !is_string($route->action)
                || !preg_match('/\A[a-z0-9]+(?:_[a-z0-9]+){2,}\z/i', $route->action)
                || strlen($route->action) > 128 || !$this->isList($route->bundles, 32)
            ) {
                throw new UnexpectedValueException('Each route requires a positive store ID, action, and bundle list.');
            }
            $key = $route->store_id . ':' . $route->action;
            if (isset($routes[$key])) {
                throw new UnexpectedValueException('Duplicate store and action in bundle manifest: ' . $key);
            }

            $assets = [];
            $bundles = [];
            foreach ($route->bundles as $bundle) {
                $definition = $this->decodeBundle($bundle, $built);
                foreach ($definition['assets'] as $path) {
                    if (isset($assets[$path])) {
                        throw new UnexpectedValueException('An asset may appear only once per store and action: ' . $path);
                    }
                    $assets[$path] = true;
                }
                $bundles[$definition['assets'][0]] = $definition;
            }
            $routes[$key] = $bundles;
        }
        return ['deployment' => $manifest->deployment ?? null, 'routes' => $routes];
    }

    public function isDeployment(mixed $value): bool
    {
        return is_string($value) && (bool) preg_match('/\A[0-9]{1,20}\z/', $value);
    }

    private function decodeBundle(mixed $bundle, bool $built): array
    {
        $keys = ['type', 'assets', 'minify'];
        if ($built) {
            $keys[] = 'output';
        }
        if (!$this->hasKeys($bundle, $keys, ['font_display'])
            || !in_array($bundle->type, ['css', 'js'], true)
            || !is_bool($bundle->minify) || !$this->isList($bundle->assets, 32)
        ) {
            throw new UnexpectedValueException('Each bundle requires a type, an ordered asset list, and a minify flag.');
        }

        $fontDisplay = property_exists($bundle, 'font_display');
        if ($fontDisplay && ($bundle->type !== 'css'
            || !in_array($bundle->font_display, ['swap', 'optional', 'fallback'], true))
        ) {
            throw new UnexpectedValueException('CSS font_display must be swap, optional, or fallback.');
        }
        if (count($bundle->assets) === 1 && !$bundle->minify && !$fontDisplay) {
            throw new UnexpectedValueException('A single asset requires minification or a font display strategy.');
        }

        $directory = null;
        $type = $bundle->type;
        foreach ($bundle->assets as $path) {
            if (!is_string($path) || strlen($path) > 512
                || !preg_match('~\Afrontend/(?:[A-Za-z0-9_][A-Za-z0-9_.-]*/){3,}'
                    . '[A-Za-z0-9_][A-Za-z0-9_.-]*\.' . $type . '\z~', $path)
                || str_starts_with(basename($path), 'kramkit-pagespeed-')
            ) {
                throw new UnexpectedValueException('An asset must be a deployed frontend path with the bundle extension.');
            }
            $directory ??= dirname($path);
            if (dirname($path) !== $directory) {
                throw new UnexpectedValueException('Every asset in a bundle must share the same directory.');
            }
        }
        if ($built && (!is_string($bundle->output) || dirname($bundle->output) !== $directory
            || !preg_match('/\Akramkit-pagespeed-[a-f0-9]{64}\.' . $type . '\z/', basename($bundle->output)))
        ) {
            throw new UnexpectedValueException('Invalid published bundle path.');
        }
        return get_object_vars($bundle);
    }

    private function hasKeys(mixed $value, array $keys, array $optional = []): bool
    {
        if (!$value instanceof \stdClass) {
            return false;
        }
        $properties = array_keys(get_object_vars($value));
        return array_diff($keys, $properties) === [] && array_diff($properties, $keys, $optional) === [];
    }

    private function isList(mixed $value, int $max, int $min = 1): bool
    {
        return is_array($value) && count($value) >= $min && count($value) <= $max;
    }
}

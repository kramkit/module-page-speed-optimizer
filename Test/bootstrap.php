<?php
declare(strict_types=1);

$root = getenv('MAGENTO_ROOT') ?: getcwd();
if (!is_file($root . '/vendor/autoload.php')) {
    throw new RuntimeException('Run tests from Magento root or set MAGENTO_ROOT.');
}
require_once $root . '/vendor/autoload.php';
spl_autoload_register(static function (string $class): void {
    $prefix = 'KramKit\\PageSpeedOptimizer\\';
    if (str_starts_with($class, $prefix)) {
        $path = dirname(__DIR__) . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($path)) {
            require_once $path;
        }
    }
}, true, true);

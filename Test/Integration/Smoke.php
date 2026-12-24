<?php
declare(strict_types=1);

/**
 * Run from an installed Magento root. This check uses no mutable configuration,
 * customer data, network requests or persisted media generation.
 */
use KramKit\PageSpeedOptimizer\Model\Config;
use KramKit\PageSpeedOptimizer\Model\Html\Optimizer;
use KramKit\PageSpeedOptimizer\Model\Media\Batch;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\Framework\Config\Dom\UrnResolver;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Store\Model\StoreManagerInterface;

if (PHP_SAPI !== 'cli' || !is_file('app/bootstrap.php')) {
    exit(1);
}
require 'app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('frontend');
$om->configure($om->get(ConfigLoaderInterface::class)->load('frontend'));
$resolver = new UrnResolver();
libxml_set_external_entity_loader([$resolver, 'registerEntityLoader']);
$module = dirname(__DIR__, 2);
$xml = 0;
foreach (['/etc/*.xml', '/etc/*/*.xml', '/view/*/layout/*.xml'] as $pattern) {
    foreach (glob($module . $pattern) as $path) {
        $doc = new DOMDocument();
        $doc->load($path);
        $urn = $doc->documentElement->getAttribute('xsi:noNamespaceSchemaLocation');
        if (!$doc->schemaValidate($resolver->getRealPath($urn))) {
            throw new RuntimeException('Invalid Magento XML in ' . basename($path));
        }
        $xml++;
    }
}
libxml_set_external_entity_loader(null);
$om->get(KramKit\PageSpeedOptimizer\Plugin\OptimizePage::class);
$om->get(KramKit\PageSpeedOptimizer\Plugin\CriticalStyles::class);
$om->get(KramKit\PageSpeedOptimizer\Cron\PrepareMedia::class);
$om->get(KramKit\PageSpeedOptimizer\Cron\Warm::class);
$om->get(KramKit\PageSpeedOptimizer\Controller\Beacon\Index::class);
$om->get(KramKit\PageSpeedOptimizer\Model\Vitals\Cleanup::class);
$revisions = $om->get(KramKit\PageSpeedOptimizer\Model\Release\Revisions::class);
$config = $om->get(Config::class);
$optimizer = $om->get(Optimizer::class);
$batch = $om->get(Batch::class);
$body = '<!doctype html><html><head><title>Café</title></head><body><main>'
    . '<img src="/media/wysiwyg/example.jpg" alt="東京"></main></body></html>';
foreach ($om->get(StoreManagerInterface::class)->getStores() as $store) {
    $id = (int)$store->getId();
    if ($config->eligible('checkout_cart_index', $id, '/checkout/cart/')
        || $optimizer->run($body, 'customer_account_index', $id)['html'] !== $body) {
        throw new RuntimeException('Sensitive page handling failed.');
    }
    $revisions->recent($id, 1);
    $pass = $optimizer->run($body, 'cms_index_index', $id);
    if (!str_contains($pass['html'], '東京') || !str_contains($pass['html'], 'Café')
        || !isset($batch->status($id)['available'])) {
        throw new RuntimeException('Storefront pipeline check failed.');
    }
    printf("Store %d | mode %s | render and scope checks passed\n", $id, $config->value('general/mode', $id));
}
printf("Validated %d XML files.\n", $xml);

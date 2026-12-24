<?php

declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Dev;

use Aws\Credentials\CredentialProvider;
use Aws\S3\S3Client;
use DomainException;
use InvalidArgumentException;
use KramKit\PageSpeedOptimizer\Model\Media\Index;
use KramKit\PageSpeedOptimizer\Model\Media\Paths;
use KramKit\PageSpeedOptimizer\Model\Media\Publisher;
use Magento\Framework\App\Filesystem\DirectoryList;
use Throwable;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

const USAGE = 'Run from the Magento root.' . PHP_EOL
    . 'Usage: php <module>/dev/publish-media.php --bucket=NAME --region=REGION [--prefix=PREFIX] [--apply] -- PATH ...'
    . PHP_EOL . 'Paths are relative to pub/media. Omit --apply for local verification only.' . PHP_EOL;

/** @return array{options: array<string, string|bool>, paths: list<string>} */
function parseArguments(array $arguments): array
{
    $separator = array_search('--', $arguments, true);
    if ($separator === false) {
        throw new InvalidArgumentException('Use -- before the generated paths.');
    }
    $options = [];
    foreach (array_slice($arguments, 0, $separator) as $argument) {
        if ($argument === '--apply') {
            $name = 'apply';
            $value = true;
        } elseif (preg_match('/^--(bucket|region|prefix)=(.+)$/D', $argument, $parts)) {
            [, $name, $value] = $parts;
        } else {
            throw new InvalidArgumentException('Unrecognized or empty option.');
        }
        if (isset($options[$name])) {
            throw new InvalidArgumentException('Specify each option once.');
        }
        $options[$name] = $value;
    }
    if (!isset($options['bucket'], $options['region'])
        || !preg_match('/^[a-z]{2}(?:-[a-z]+)+-[1-9][0-9]?$/D', $options['region'])
        || strlen($options['region']) > 32
    ) {
        throw new InvalidArgumentException('Supply a bucket and an AWS region.');
    }
    return ['options' => $options, 'paths' => array_slice($arguments, $separator + 1)];
}

$arguments = array_slice($argv, 1);
if ($arguments === ['--help']) {
    fwrite(STDOUT, USAGE);
    exit(0);
}

try {
    ['options' => $options, 'paths' => $selected] = parseArguments($arguments);
} catch (InvalidArgumentException $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL . USAGE);
    exit(2);
}

$root = getcwd();
if ($root === false || !is_file($root . '/bin/magento') || !is_file($root . '/vendor/autoload.php')) {
    fwrite(STDERR, 'Run this tool from an installed Magento root.' . PHP_EOL);
    exit(2);
}

try {
    require_once $root . '/vendor/autoload.php';
    foreach (['ImageInfo', 'Paths', 'Index', 'Publisher'] as $class) {
        require_once dirname(__DIR__) . '/Model/Media/' . $class . '.php';
    }
    $client = null;
    if (isset($options['apply'])) {
        if (!class_exists(S3Client::class)) {
            fwrite(STDERR, 'Apply requires the optional AWS SDK for PHP in Magento vendor/.' . PHP_EOL);
            exit(2);
        }
        $client = new S3Client([
            'version' => '2006-03-01',
            'region' => $options['region'],
            'credentials' => CredentialProvider::env(),
            'ignore_configured_endpoint_urls' => true,
            'retries' => 0,
            'http' => ['connect_timeout' => 5, 'timeout' => 20, 'allow_redirects' => false],
        ]);
    }
    $paths = new Paths(new DirectoryList($root));
    $publisher = new Publisher($paths, new Index($paths));
} catch (Throwable) {
    fwrite(STDERR, 'Could not load Magento or initialize the AWS SDK.' . PHP_EOL);
    exit(2);
}

try {
    $results = $publisher->publish($selected, $options['bucket'], $options['prefix'] ?? '', $client);
} catch (DomainException $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(2);
} catch (Throwable) {
    fwrite(STDERR, 'Publication did not complete. Check local access and AWS environment credentials, then rerun the same paths.' . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, json_encode([
    'bucket' => $options['bucket'],
    'region' => $options['region'],
    'dry_run' => $client === null,
    'files' => $results,
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
foreach ($results as $result) {
    if ($result['status'] === 'error' || $result['status'] === 'conflict') {
        exit(1);
    }
}
exit(0);

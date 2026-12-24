<?php

declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Model\Audit;

use KramKit\PageSpeedOptimizer\Model\Config;
use Magento\Framework\App\Filesystem\DirectoryList;

/** Stores private, bounded Lighthouse metric histories under var/. */
final class History
{
    private const RETENTION = 500;
    private const MAX_JSON_BYTES = 8_388_608;

    public function __construct(private DirectoryList $directoryList, private Config $config)
    {
    }

    /** @return array<string, mixed> */
    public function import(string $json, int $storeId): array
    {
        if ($storeId <= 0 || strlen($json) > self::MAX_JSON_BYTES) {
            throw new \InvalidArgumentException('Invalid store ID or Lighthouse file size.');
        }
        $document = json_decode($json, true, 128, JSON_THROW_ON_ERROR);
        if (!is_array($document)) {
            throw new \InvalidArgumentException('The Lighthouse document must be a JSON object.');
        }
        $report = is_array($document['lighthouseResult'] ?? null) ? $document['lighthouseResult'] : $document;
        $audits = $report['audits'] ?? null;
        if (!is_array($audits)) {
            throw new \InvalidArgumentException('The JSON does not contain Lighthouse audits.');
        }
        $metrics = [
            'lcp_ms' => $this->numericAudit($audits, 'largest-contentful-paint'),
            'cls' => $this->numericAudit($audits, 'cumulative-layout-shift'),
            'tbt_ms' => $this->numericAudit($audits, 'total-blocking-time'),
            'score' => $this->score($report),
        ];
        $rawUrl = $report['finalDisplayedUrl'] ?? $report['finalUrl'] ?? null;
        if (!is_string($rawUrl) || filter_var($rawUrl, FILTER_VALIDATE_URL) === false
            || !in_array(strtolower((string)parse_url($rawUrl, PHP_URL_SCHEME)), ['http', 'https'], true)
            || !is_string(parse_url($rawUrl, PHP_URL_HOST))) {
            throw new \InvalidArgumentException('A valid audited HTTP or HTTPS URL is required.');
        }
        $path = $this->safePath($rawUrl);
        $when = $report['fetchTime'] ?? null;
        $measured = is_string($when) && preg_match('/^\d{4}-\d{2}-\d{2}T/', $when) ? strtotime($when) : false;
        $scheme = strtolower((string)parse_url($rawUrl, PHP_URL_SCHEME));
        $port = parse_url($rawUrl, PHP_URL_PORT) ?? ($scheme === 'https' ? 443 : 80);
        $origin = hash('sha256', $scheme . '://' . strtolower((string)parse_url($rawUrl, PHP_URL_HOST)) . ':' . $port);
        $settings = $report['configSettings'] ?? [];
        $formFactor = $settings['formFactor'] ?? $settings['emulatedFormFactor'] ?? '';
        $device = is_string($formFactor) ? strtolower($formFactor) : '';
        if (!in_array($device, ['mobile', 'desktop'], true)) {
            throw new \InvalidArgumentException('Unsupported Lighthouse form factor.');
        }

        $file = $this->file($storeId);
        if (is_link($file . '.lock') || is_link($file)) {
            throw new \RuntimeException('Audit history must use regular files.');
        }
        $handle = fopen($file . '.lock', 'c');
        if ($handle === false) {
            throw new \RuntimeException('Unable to access audit history.');
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                throw new \RuntimeException('Unable to lock audit history.');
            }
            $records = $this->read($file);
            $previous = null;
            foreach ($records as $record) {
                if (($record['origin'] ?? null) === $origin && $record['path'] === $path && $record['device'] === $device) {
                    $previous = $record;
                    break;
                }
            }
            $budgets = $this->budgets($storeId);
            $regressions = $this->regressions($metrics, $previous['metrics'] ?? null);
            $regressionLimit = $this->configNumber('budget/regression', $storeId, 10.0);
            $passed = true;
            foreach ($metrics as $key => $value) {
                $regression = $regressions[$key];
                $overBudget = $key === 'score' ? (float)$value < (float)$budgets[$key] : (float)$value > (float)$budgets[$key];
                if ($overBudget || (is_float($regression) && $regression > $regressionLimit)) {
                    $passed = false;
                }
            }
            $record = [
                'id' => bin2hex(random_bytes(12)),
                'captured_at' => gmdate('Y-m-d\TH:i:s\Z'),
                'store_id' => $storeId,
                'measured_at' => $measured ?: null,
                'origin' => $origin,
                'path' => $path,
                'device' => $device,
                'metrics' => $metrics,
                'budgets' => $budgets,
                'regressions' => $regressions,
                'regression_limit' => $regressionLimit,
                'passed' => $passed,
            ];
            array_unshift($records, $record);
            $records = array_slice($records, 0, self::RETENTION);
            $this->write($file, $records);
            return $record;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** @return list<array<string, mixed>> Latest first. */
    public function recent(int $storeId): array
    {
        if ($storeId <= 0) {
            throw new \InvalidArgumentException('Invalid store ID.');
        }
        return $this->read($this->file($storeId));
    }

    private function numericAudit(array $audits, string $key): float
    {
        $value = $audits[$key]['numericValue'] ?? null;
        if (!is_numeric($value) || (float)$value < 0 || !is_finite((float)$value)) {
            throw new \InvalidArgumentException('Missing or invalid Lighthouse metric: ' . $key);
        }
        return round((float)$value, 3);
    }

    private function score(array $report): float
    {
        $score = $report['categories']['performance']['score'] ?? $report['audits']['performance']['score'] ?? null;
        if (!is_numeric($score) || (float)$score < 0 || (float)$score > 1) {
            throw new \InvalidArgumentException('Missing or invalid Lighthouse performance score.');
        }
        return round((float)$score * 100, 2);
    }

    private function safePath(string $input): string
    {
        $path = parse_url($input, PHP_URL_PATH);
        if (!is_string($path) || $path === '') {
            $path = '/';
        }
        $path = '/' . ltrim($path, '/');
        $path = preg_replace('~/+~', '/', $path) ?? '/';
        if (strlen($path) > 512 || preg_match('/[\x00-\x1F\x7F]/', $path) || preg_match('//u', $path) !== 1) {
            throw new \InvalidArgumentException('Invalid audited path.');
        }
        return $path;
    }

    private function budgets(int $storeId): array
    {
        return [
            'lcp_ms' => $this->configNumber('budget/lcp', $storeId, 2500.0),
            'cls' => $this->configNumber('budget/cls', $storeId, 0.1),
            'tbt_ms' => $this->configNumber('budget/tbt', $storeId, 200.0),
            'score' => $this->configNumber('budget/score', $storeId, 90.0),
        ];
    }

    private function configNumber(string $path, int $storeId, float $default): float
    {
        $value = $this->config->value($path, $storeId);
        return is_numeric($value) && is_finite((float)$value) && (float)$value >= 0 ? (float)$value : $default;
    }

    private function regressions(array $current, ?array $previous): array
    {
        $result = [];
        foreach ($current as $key => $value) {
            $prior = $previous[$key] ?? null;
            $worse = $key === 'score' ? (is_numeric($prior) && $value < $prior) : (is_numeric($prior) && $value > $prior);
            $result[$key] = !is_numeric($prior) || (float)$prior === 0.0
                ? null
                : ($worse ? round(abs($value - (float)$prior) / (float)$prior * 100, 2) : 0.0);
        }
        return $result;
    }

    private function file(int $storeId): string
    {
        $directory = $this->directoryList->getPath(DirectoryList::VAR_DIR) . '/kramkit-pagespeed/audits';
        if (is_link(dirname($directory)) || is_link($directory)) {
            throw new \RuntimeException('Audit history must use a private directory.');
        }
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Unable to create audit history directory.');
        }
        return $directory . '/store-' . $storeId . '.json';
    }

    private function read(string $file): array
    {
        if (!is_file($file) || is_link($file)) {
            return [];
        }
        $contents = file_get_contents($file, false, null, 0, self::MAX_JSON_BYTES + 1);
        if ($contents === false || strlen($contents) > self::MAX_JSON_BYTES) {
            throw new \RuntimeException('Audit history is unavailable.');
        }
        $records = json_decode($contents, true, 64, JSON_THROW_ON_ERROR);
        return is_array($records) ? array_slice(array_values($records), 0, self::RETENTION) : [];
    }

    private function write(string $file, array $records): void
    {
        $temporary = tempnam(dirname($file), '.audit-');
        if ($temporary === false) {
            throw new \RuntimeException('Unable to write audit history.');
        }
        try {
            chmod($temporary, 0600);
            $payload = json_encode($records, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if (file_put_contents($temporary, $payload, LOCK_EX) !== strlen($payload)
                || !rename($temporary, $file)) {
                throw new \RuntimeException('Unable to write audit history.');
            }
            chmod($file, 0600);
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
}

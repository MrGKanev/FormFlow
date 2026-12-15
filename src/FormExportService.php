<?php

declare(strict_types=1);

namespace formflow;

use RuntimeException;
use Throwable;

final class FormExportService
{
    public function __construct(
        private readonly string $root,
        private readonly SubmissionApprovalRepositoryInterface $submissions,
        private readonly ?ExportDelivery $delivery = null
    ) {
    }

    /** @param array<string, mixed> $config
     * @return iterable<array<string, mixed>> */
    private function entries(string $formId, array $config): iterable
    {
        foreach ($this->submissions->iteratePublic($formId, $config) as $row) {
            $payload = json_decode((string) $row['payload'], true, flags: JSON_THROW_ON_ERROR);
            if (!is_array($payload)) {
                throw new RuntimeException('Invalid submission payload.');
            }
            $values = [];
            foreach ($config['fields'] as $field) {
                $value = $payload[$field] ?? null;
                // Upload descriptors and nested data can contain private paths or unselected fields.
                $values[$field] = is_scalar($value) || $value === null ? $value : null;
            }
            foreach ($config['filters'] as $filter) {
                $value = $values[$filter['field']];
                $text = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
                $expected = $filter['value'];
                $numeric = is_numeric($value) && is_finite((float) $value);
                $matches = match ($filter['operator']) {
                    'eq' => $text === $expected,
                    'ne' => $text !== $expected,
                    'contains' => str_contains($text, $expected),
                    'starts_with' => str_starts_with($text, $expected),
                    'gt' => $numeric && (float) $value > (float) $expected,
                    'gte' => $numeric && (float) $value >= (float) $expected,
                    'lt' => $numeric && (float) $value < (float) $expected,
                    'lte' => $numeric && (float) $value <= (float) $expected,
                    'empty' => $value === null || $value === '',
                    'not_empty' => $value !== null && $value !== '',
                    default => throw new RuntimeException('Invalid export filter operator.'),
                };
                if (!$matches) {
                    continue 2;
                }
            }
            $entry = [];
            foreach ($values as $field => $value) {
                if ($value === '') {
                    if ($config['empty_values'] === 'omit') {
                        continue;
                    }
                    $value = $config['empty_values'] === 'null' ? null : $value;
                }
                if ($value === null) {
                    if ($config['null_values'] === 'omit') {
                        continue;
                    }
                    $value = $config['null_values'] === 'empty' ? '' : null;
                }
                $entry[$config['mapping'][$field] ?? $field] = $value;
            }
            yield (int) $row['id'] => $entry;
        }
    }

    /** @param array<string, mixed> $config */
    public function preview(string $formId, array $config): string
    {
        $config = ExportConfig::normalize($config);
        $entries = function () use ($formId, $config): iterable {
            $count = 0;
            foreach ($this->entries($formId, $config) as $id => $entry) {
                yield $id => $entry;
                if (++$count >= 20) {
                    break;
                }
            }
        };
        $handle = fopen('php://temp', 'w+b');
        if ($handle === false) {
            throw new RuntimeException('Cannot open export preview.');
        }
        try {
            if ($config['mode'] === 'incremental') {
                $delta = new IncrementalExport(':memory:');
                $batch = $delta->prepare($entries(), hash('sha256', json_encode($config, JSON_THROW_ON_ERROR)), []);
                ExportWriter::write($handle, $delta->entries($batch), $config, Clock::nowIso());
            } else {
                ExportWriter::write($handle, $entries(), $config, Clock::nowIso());
            }
            rewind($handle);
            return (string) stream_get_contents($handle);
        } finally {
            fclose($handle);
        }
    }

    /** @return array<string, mixed> */
    public function status(string $formId): array
    {
        $path = $this->statePath($formId);
        if (!is_file($path)) {
            return [];
        }
        $state = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($state)) {
            throw new RuntimeException('Invalid export state.');
        }
        return $state;
    }

    /** @param array<string, mixed> $config
     * @return array<string, mixed> */
    public function run(string $formId, array $config, bool $sync = false, bool $scheduled = false): array
    {
        $config = ExportConfig::normalize($config);
        if (!$config['enabled']) {
            return ['result' => 'disabled'];
        }
        if ($scheduled && $config['triggers'] === []) {
            return ['result' => 'not_due'];
        }
        $statePath = $this->statePath($formId);
        $lockPath = ExportFiles::path(dirname($statePath), 'job.lock', $this->root);
        $lock = fopen($lockPath, 'c');
        if ($lock === false) {
            throw new RuntimeException('Cannot open export lock.');
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return ['result' => 'busy'];
        }
        $started = microtime(true);
        try {
            $state = $this->status($formId);
            $changes = $this->submissions->exportChanges($formId);
            $configHash = hash('sha256', json_encode($config, JSON_THROW_ON_ERROR));
            if ($scheduled && ($state['config_hash'] ?? null) === $configHash) {
                $ready = !empty($state['failures']) ? (int) ($state['next_run'] ?? 0) : (int) ($state['rate_ready'] ?? $state['next_run'] ?? 0);
                if ($ready > time()) {
                    return ['result' => 'not_due'];
                }
                $dirty = false;
                foreach ($config['triggers'] as $trigger) {
                    if ($trigger !== 'schedule' && ($changes[$trigger . '_revision'] ?? 0) > ($state['revisions'][$trigger . '_revision'] ?? 0)) {
                        $dirty = true;
                    }
                }
                $scheduleDue = in_array('schedule', $config['triggers'], true) && ($config['cron'] === '' || (int) ($state['next_schedule'] ?? 0) <= time());
                if (empty($state['failures']) && empty($state['sync_pending']) && !$scheduleDue && !$dirty) {
                    return ['result' => 'not_due'];
                }
                if ($dirty && (int) ($changes['changed_at'] ?? 0) + $config['debounce_seconds'] > time() && empty($state['failures']) && !$scheduleDue) {
                    return ['result' => 'debouncing'];
                }
            }
            $previousMode = $state['mode'] ?? 'full';
            $state['mode'] = $config['mode'];
            $state['config_hash'] = $configHash;
            $state['last_attempt'] = Clock::nowIso();
            $stage = 'local export';
            $spool = null;
            $files = [];
            try {
                $outputs = [['filename' => $config['filename'], 'format' => $config['format']], ...$config['destinations']];
                if ($config['mode'] === 'incremental') {
                    foreach ($outputs as $output) {
                        $outputs[] = ['filename' => ExportConfig::snapshotFilename($output['filename']), 'format' => $output['format'], 'snapshot' => true];
                    }
                }
                $paths = [];
                foreach ($outputs as $output) {
                    $paths[$output['filename']] = ExportFiles::path($this->root . '/storage/exports/' . hash('sha256', $formId), $output['filename'], $this->root);
                }
                $delta = null;
                $batch = null;
                if ($config['mode'] === 'incremental') {
                    $delta = new IncrementalExport(ExportFiles::path(dirname($statePath), 'incremental.sqlite', $this->root));
                    $batch = $delta->prepare($this->entries($formId, $config), $configHash, $changes, $previousMode !== 'incremental');
                    $changes = $batch['revisions'];
                    $state['cursor'] = $batch['cursor'];
                    $state['snapshot_count'] = $batch['snapshot_count'];
                } else {
                    // All formats replay one filtered snapshot, even when submissions change mid-job.
                    $spool = tmpfile();
                    if ($spool === false) {
                        throw new RuntimeException('Cannot spool export records.');
                    }
                    foreach ($this->entries($formId, $config) as $entry) {
                        $line = json_encode((object) $entry, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
                        if (fwrite($spool, $line) !== strlen($line)) {
                            throw new RuntimeException('Cannot spool export records.');
                        }
                    }
                }
                $changed = false;
                foreach ($outputs as $output) {
                    $fileConfig = array_replace($config, $output);
                    $entries = $delta !== null ? $delta->entries($batch, !empty($output['snapshot'])) : $this->replay($spool);
                    $file = $this->export($entries, $fileConfig, $paths[$output['filename']], $state['files'][$output['filename']] ?? []);
                    $file['output'] = 'storage/exports/' . hash('sha256', $formId) . '/' . $output['filename'];
                    $files[$output['filename']] = $file;
                    $changed = $changed || $file['changed'];
                }
                // Finish writing every format before replacing any published file.
                // shortcut: renames are per file; use a directory swap if crash-atomic batches are required.
                foreach ($files as $filename => $file) {
                    if ($file['temporary'] !== null && !rename($file['temporary'], $paths[$filename])) {
                        throw new RuntimeException('Cannot publish export file.');
                    }
                    unset($files[$filename]['temporary']);
                }
                $primary = $files[$config['filename']];
                $count = $primary['record_count'];
                $state['last_export'] = Clock::nowIso();
                $state['checksum'] = $primary['checksum'];
                $state['record_count'] = $count;
                $state['file_size'] = $primary['file_size'];
                $state['output'] = $primary['output'];
                $state['files'] = $files;
                if ($config['version_limit'] > 0) {
                    $stage = 'export versioning';
                    $state['version'] = (new ExportVersions($this->root))->save($formId, $paths, $config['version_limit']);
                }
                $targets = $config['deliveries'];
                if ($config['repository'] !== '') {
                    array_unshift($targets, ['type' => 'git'] + array_intersect_key($config, array_flip(['repository', 'branch', 'target_directory', 'username', 'token_env', 'commit_message'])));
                }
                $pushed = false;
                if ($sync) {
                    $delivery = $this->delivery ?? new ExportDelivery($this->root);
                    $checksums = array_column($files, 'checksum', 'output');
                    ksort($checksums);
                    $fingerprint = hash('sha256', json_encode($checksums, JSON_THROW_ON_ERROR));
                    $activeTargets = array_map(static fn (array $target): string => hash('sha256', json_encode($target, JSON_THROW_ON_ERROR)), $targets);
                    $state['destinations'] = array_intersect_key($state['destinations'] ?? [], array_flip($activeTargets));
                    foreach ($targets as $position => $target) {
                        $targetId = hash('sha256', json_encode($target, JSON_THROW_ON_ERROR));
                        $stage = $target['type'] . ' destination #' . ($position + 1);
                        $state['destinations'][$targetId] = array_replace($state['destinations'][$targetId] ?? [], ['type' => $target['type'], 'position' => $position + 1]);
                        // Each destination acknowledges separately so a later failure never redeploys successful targets.
                        if ($target['type'] === 'git' || ($state['destinations'][$targetId]['checksum'] ?? null) !== $fingerprint) {
                            $state['destinations'][$targetId]['last_attempt'] = Clock::nowIso();
                            try {
                                $pushed = $delivery->deliver($formId, $target, $paths, $count) || $pushed;
                                $state['destinations'][$targetId] = array_replace($state['destinations'][$targetId], ['checksum' => $fingerprint, 'last_success' => Clock::nowIso(), 'error' => null]);
                            } catch (Throwable $exception) {
                                $state['destinations'][$targetId]['error'] = 'Delivery failed. Check access, authentication and connectivity.';
                                throw $exception;
                            }
                        } else {
                            $state['destinations'][$targetId]['error'] = null;
                        }
                    }
                    if ($targets !== []) {
                        $state['last_sync'] = Clock::nowIso();
                    }
                }
                $state['sync_pending'] = !$sync && $targets !== [];
                if ($delta !== null && ($sync || $targets === [])) {
                    $delta->acknowledge($batch['cursor']);
                }
                if ($delta === null) {
                    unset($state['cursor'], $state['snapshot_count']);
                }
                $state['revisions'] = $changes;
                $state['failures'] = 0;
                $state['error'] = null;
                $state['result'] = $pushed ? 'pushed' : ($changed ? 'exported' : 'unchanged');
                $state['rate_ready'] = time() + $config['interval_minutes'] * 60;
                $state['next_schedule'] = $config['cron'] === '' ? $state['rate_ready'] : ExportCron::next($config['cron'], time());
                $state['next_run'] = $config['cron'] !== '' && $config['triggers'] === ['schedule'] ? max($state['rate_ready'], $state['next_schedule']) : $state['rate_ready'];
            } catch (Throwable) {
                $state['failures'] = min(20, (int) ($state['failures'] ?? 0) + 1);
                $state['error'] = ucfirst($stage) . ' failed. Check storage permissions, payload validity, repository access and authentication.';
                $state['result'] = 'failed';
                $state['next_run'] = time() + min(86400, 60 * (2 ** $state['failures']));
                // Never log exception text: process errors may contain secrets or private paths.
            } finally {
                foreach ($files as $file) {
                    if (isset($file['temporary']) && is_file($file['temporary'])) {
                        unlink($file['temporary']);
                    }
                }
                if (is_resource($spool)) {
                    fclose($spool);
                }
            }
            $state['memory_peak_bytes'] = memory_get_peak_usage(true);
            $state['duration_ms'] = (int) round((microtime(true) - $started) * 1000);
            $history = is_array($state['history'] ?? null) ? $state['history'] : [];
            $history[] = ['at' => Clock::nowIso(), 'result' => $state['result'], 'error' => $state['error'], 'duration_ms' => $state['duration_ms'], 'memory_peak_bytes' => $state['memory_peak_bytes'], 'record_count' => $state['record_count'] ?? 0, 'file_size' => array_sum(array_column($state['files'] ?? [], 'file_size'))];
            $state['history'] = array_slice($history, -100);
            ExportFiles::write($statePath, json_encode($state, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            return $state;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @param iterable<array<string, mixed>> $entries
     * @param array<string, mixed> $config
     * @param array<string, mixed> $previous
     * @return array<string, mixed> */
    private function export(iterable $entries, array $config, string $output, array $previous): array
    {
        $temporary = tempnam(dirname($output), '.export-');
        if ($temporary === false) {
            throw new RuntimeException('Cannot create export file.');
        }
        $handle = fopen($temporary, 'wb');
        if ($handle === false) {
            unlink($temporary);
            throw new RuntimeException('Cannot open export file.');
        }
        $staged = false;
        try {
            $summary = ExportWriter::write($handle, $entries, $config, Clock::nowIso());
            if (!fflush($handle)) {
                throw new RuntimeException('Cannot flush export file.');
            }
            fclose($handle);
            $checksum = hash_file('sha256', $temporary);
            if ($checksum === false) {
                throw new RuntimeException('Cannot checksum export.');
            }
            $existing = is_file($output) ? hash_file('sha256', $output) : null;
            $changed = $existing !== $checksum;
            if (($previous['content_checksum'] ?? null) === $summary['content_checksum'] && ($previous['checksum'] ?? null) === $existing) {
                $changed = false;
                $checksum = $existing;
            }
            $staged = $changed;
            return ['temporary' => $changed ? $temporary : null, 'changed' => $changed, 'checksum' => $checksum, 'content_checksum' => $summary['content_checksum'], 'record_count' => $summary['count'], 'file_size' => filesize($changed ? $temporary : $output), 'format' => $config['format']];
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
            if (!$staged && is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    /** @param resource $spool
     * @return iterable<array<string, mixed>> */
    private function replay($spool): iterable
    {
        if (!rewind($spool)) {
            throw new RuntimeException('Cannot replay export records.');
        }
        while (($line = fgets($spool)) !== false) {
            yield json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        }
        if (!feof($spool)) {
            throw new RuntimeException('Cannot read export records.');
        }
    }

    private function statePath(string $formId): string
    {
        return ExportFiles::path($this->root . '/storage/runtime/exports/' . hash('sha256', $formId), 'state.json', $this->root);
    }
}

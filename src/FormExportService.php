<?php

declare(strict_types=1);

namespace formflow;

use RuntimeException;
use Throwable;

final class FormExportService
{
    public function __construct(
        private readonly string $root,
        private readonly SubmissionApprovalRepositoryInterface $submissions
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
            yield $entry;
        }
    }

    /** @param array<string, mixed> $config */
    public function preview(string $formId, array $config): string
    {
        $config = ExportConfig::normalize($config);
        $entries = function () use ($formId, $config): iterable {
            $count = 0;
            foreach ($this->entries($formId, $config) as $entry) {
                yield $entry;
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
            ExportWriter::write($handle, $entries(), $config, Clock::nowIso());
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
        $lockPath = ExportFiles::path(dirname($statePath), 'job.lock');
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
                if ((int) ($state['next_run'] ?? 0) > time()) {
                    return ['result' => 'not_due'];
                }
                $dirty = false;
                foreach ($config['triggers'] as $trigger) {
                    if ($trigger !== 'schedule' && ($changes[$trigger . '_revision'] ?? 0) > ($state['revisions'][$trigger . '_revision'] ?? 0)) {
                        $dirty = true;
                    }
                }
                if (empty($state['failures']) && empty($state['sync_pending']) && !in_array('schedule', $config['triggers'], true) && !$dirty) {
                    return ['result' => 'not_due'];
                }
                if ($dirty && (int) ($changes['changed_at'] ?? 0) + $config['debounce_seconds'] > time() && empty($state['failures'])) {
                    return ['result' => 'debouncing'];
                }
            }
            $state['config_hash'] = $configHash;
            $state['last_attempt'] = Clock::nowIso();
            $stage = 'local export';
            $spool = null;
            try {
                $outputs = [['filename' => $config['filename'], 'format' => $config['format']], ...$config['destinations']];
                $paths = [];
                foreach ($outputs as $output) {
                    $paths[$output['filename']] = ExportFiles::path($this->root . '/storage/exports/' . hash('sha256', $formId), $output['filename']);
                }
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
                $files = [];
                $changed = false;
                foreach ($outputs as $output) {
                    $fileConfig = array_replace($config, $output);
                    $file = $this->export($spool, $fileConfig, $paths[$output['filename']], $state['files'][$output['filename']] ?? []);
                    $file['output'] = 'storage/exports/' . hash('sha256', $formId) . '/' . $output['filename'];
                    $files[$output['filename']] = $file;
                    $changed = $changed || $file['changed'];
                }
                $primary = $files[$config['filename']];
                $count = $primary['record_count'];
                $state['last_export'] = Clock::nowIso();
                $state['checksum'] = $primary['checksum'];
                $state['record_count'] = $count;
                $state['file_size'] = $primary['file_size'];
                $state['output'] = $primary['output'];
                $state['files'] = $files;
                $pushed = false;
                if ($sync && $config['repository'] !== '') {
                    $stage = 'Git synchronization';
                    $pushed = (new GitExportSync($this->root))->sync($formId, $config, $paths, $count);
                    $state['last_sync'] = Clock::nowIso();
                }
                $state['sync_pending'] = !$sync && $config['repository'] !== '';
                $state['revisions'] = $changes;
                $state['failures'] = 0;
                $state['error'] = null;
                $state['result'] = $pushed ? 'pushed' : ($changed ? 'exported' : 'unchanged');
                $state['next_run'] = time() + $config['interval_minutes'] * 60;
            } catch (Throwable) {
                $state['failures'] = min(20, (int) ($state['failures'] ?? 0) + 1);
                $state['error'] = ucfirst($stage) . ' failed. Check storage permissions, payload validity, repository access and authentication.';
                $state['result'] = 'failed';
                $state['next_run'] = time() + min(86400, 60 * (2 ** $state['failures']));
                // Never log exception text: process errors may contain secrets or private paths.
            } finally {
                if (is_resource($spool)) {
                    fclose($spool);
                }
            }
            $state['duration_ms'] = (int) round((microtime(true) - $started) * 1000);
            $history = is_array($state['history'] ?? null) ? $state['history'] : [];
            $history[] = ['at' => Clock::nowIso(), 'result' => $state['result'], 'error' => $state['error'], 'duration_ms' => $state['duration_ms'], 'record_count' => $state['record_count'] ?? 0, 'file_size' => array_sum(array_column($state['files'] ?? [], 'file_size'))];
            $state['history'] = array_slice($history, -100);
            ExportFiles::write($statePath, json_encode($state, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            return $state;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @param resource $spool
     * @param array<string, mixed> $config
     * @param array<string, mixed> $previous
     * @return array<string, mixed> */
    private function export($spool, array $config, string $output, array $previous): array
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
        try {
            $entries = static function () use ($spool): iterable {
                if (!rewind($spool)) {
                    throw new RuntimeException('Cannot replay export records.');
                }
                while (($line = fgets($spool)) !== false) {
                    yield json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                }
                if (!feof($spool)) {
                    throw new RuntimeException('Cannot read export records.');
                }
            };
            $summary = ExportWriter::write($handle, $entries(), $config, Clock::nowIso());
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
            if ($changed && !rename($temporary, $output)) {
                throw new RuntimeException('Cannot publish export file.');
            }
            return ['changed' => $changed, 'checksum' => $checksum, 'content_checksum' => $summary['content_checksum'], 'record_count' => $summary['count'], 'file_size' => filesize($output), 'format' => $config['format']];
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    private function statePath(string $formId): string
    {
        return ExportFiles::path($this->root . '/storage/runtime/exports/' . hash('sha256', $formId), 'state.json');
    }
}

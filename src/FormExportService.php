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
        foreach ($this->submissions->iterateApproved($formId) as $row) {
            $payload = json_decode((string) $row['payload'], true, flags: JSON_THROW_ON_ERROR);
            if (!is_array($payload)) {
                throw new RuntimeException('Invalid submission payload.');
            }
            $entry = [];
            foreach ($config['fields'] as $field) {
                $value = $payload[$field] ?? null;
                // Upload descriptors and nested data can contain private paths or unselected fields.
                $entry[$field] = is_scalar($value) || $value === null ? $value : null;
            }
            yield $entry;
        }
    }

    /** @param array<string, mixed> $config */
    public function preview(string $formId, array $config): string
    {
        $config = ExportConfig::normalize($config);
        $entries = [];
        foreach ($this->entries($formId, $config) as $entry) {
            $entries[] = $entry;
            if (count($entries) >= 20) {
                break;
            }
        }
        return json_encode(['schema_version' => '1.0', 'entries' => $entries, 'preview_limit' => 20], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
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
        try {
            $state = $this->status($formId);
            if ($scheduled && (int) ($state['next_run'] ?? 0) > time()) {
                return ['result' => 'not_due'];
            }
            try {
                $output = ExportFiles::path($this->root . '/storage/exports/' . hash('sha256', $formId), $config['filename']);
                [$changed, $count, $checksum] = $this->export($formId, $config, $output);
                $state['last_export'] = Clock::nowIso();
                $state['checksum'] = $checksum;
                $state['record_count'] = $count;
                $state['file_size'] = filesize($output);
                $state['output'] = 'storage/exports/' . hash('sha256', $formId) . '/' . $config['filename'];
                $pushed = false;
                if ($sync && $config['repository'] !== '') {
                    $pushed = (new GitExportSync($this->root))->sync($formId, $config, $output, $count);
                    $state['last_sync'] = Clock::nowIso();
                }
                $state['failures'] = 0;
                $state['error'] = null;
                $state['result'] = $pushed ? 'pushed' : ($changed ? 'exported' : 'unchanged');
                $state['next_run'] = time() + $config['interval_minutes'] * 60;
            } catch (Throwable) {
                $state['failures'] = min(20, (int) ($state['failures'] ?? 0) + 1);
                $state['error'] = 'Export or Git synchronization failed. Check storage permissions, payload validity, repository access and authentication.';
                $state['result'] = 'failed';
                $state['next_run'] = time() + min(86400, 60 * (2 ** $state['failures']));
                // Never log exception text: process errors may contain secrets or private paths.
            }
            $history = is_array($state['history'] ?? null) ? $state['history'] : [];
            $history[] = ['at' => Clock::nowIso(), 'result' => $state['result'], 'error' => $state['error']];
            $state['history'] = array_slice($history, -20);
            ExportFiles::write($statePath, json_encode($state, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            return $state;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @param array<string, mixed> $config
     * @return array{bool, int, string} */
    private function export(string $formId, array $config, string $output): array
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
            $write = static function (string $content) use ($handle): void {
                if (fwrite($handle, $content) !== strlen($content)) {
                    throw new RuntimeException('Cannot write export file.');
                }
            };
            $write('{"schema_version":"1.0","entries":[');
            $count = 0;
            foreach ($this->entries($formId, $config) as $entry) {
                $write(($count === 0 ? '' : ',') . json_encode((object) $entry, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                $count++;
            }
            $write('],"total_records":' . $count . "}\n");
            if (!fflush($handle)) {
                throw new RuntimeException('Cannot flush export file.');
            }
            fclose($handle);
            $checksum = hash_file('sha256', $temporary);
            if ($checksum === false) {
                throw new RuntimeException('Cannot checksum export.');
            }
            $changed = !is_file($output) || hash_file('sha256', $output) !== $checksum;
            if ($changed && !rename($temporary, $output)) {
                throw new RuntimeException('Cannot publish export file.');
            }
            return [$changed, $count, $checksum];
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

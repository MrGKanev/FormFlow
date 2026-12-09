<?php

declare(strict_types=1);

namespace formflow;

use InvalidArgumentException;

final class ExportConfig
{
    /** @return array<string, mixed> */
    public static function normalize(mixed $input): array
    {
        if ($input !== null && !is_array($input)) {
            throw new InvalidArgumentException('Export settings must be an object.');
        }
        $input ??= [];
        $enabled = !empty($input['enabled']);
        $fields = $input['fields'] ?? [];
        if (!is_array($fields) || !array_is_list($fields) || count($fields) > 100) {
            throw new InvalidArgumentException('Select up to 100 public payload fields.');
        }
        foreach ($fields as $field) {
            if (!is_string($field) || preg_match('/^[a-zA-Z][a-zA-Z0-9_-]{0,99}$/D', $field) !== 1) {
                throw new InvalidArgumentException('Public field names must start with a letter and contain only letters, numbers, dashes or underscores.');
            }
        }
        $fields = array_values(array_unique($fields));
        if ($enabled && $fields === []) {
            throw new InvalidArgumentException('Select explicit public fields before enabling exports.');
        }
        $text = static function (string $key, string $default) use ($input): string {
            $value = $input[$key] ?? $default;
            if (!is_string($value) || strlen($value) > 1000 || preg_match('/[\x00-\x1F\x7F]/', $value)) {
                throw new InvalidArgumentException('Invalid export setting: ' . $key . '.');
            }
            return trim($value);
        };
        $mode = $text('mode', 'full');
        if (!in_array($mode, ['full', 'incremental'], true)) {
            throw new InvalidArgumentException('Export mode must be full or incremental.');
        }
        $format = $text('format', 'json');
        $filename = $text('filename', 'entries.' . $format);
        self::assertOutput($filename, $format);
        $mapping = $input['mapping'] ?? [];
        if (!is_array($mapping) || count($mapping) > 100) {
            throw new InvalidArgumentException('Field mapping must be an object with up to 100 entries.');
        }
        foreach ($mapping as $source => $destination) {
            if (!in_array($source, $fields, true) || !is_string($destination) || !preg_match('/^[a-zA-Z][a-zA-Z0-9_-]{0,99}$/D', $destination)) {
                throw new InvalidArgumentException('Map only selected public fields to valid field names.');
            }
        }
        $names = array_map(static fn (string $field): string => $mapping[$field] ?? $field, $fields);
        if (count(array_unique($names)) !== count($names)) {
            throw new InvalidArgumentException('Mapped field names must be unique.');
        }
        $filters = $input['filters'] ?? [];
        if (!is_array($filters) || !array_is_list($filters) || count($filters) > 50) {
            throw new InvalidArgumentException('Use up to 50 export filters.');
        }
        $normalizedFilters = [];
        foreach ($filters as $filter) {
            if (!is_array($filter) || !in_array($filter['field'] ?? null, $fields, true)
                || !in_array($filter['operator'] ?? null, ['eq', 'ne', 'contains', 'starts_with', 'gt', 'gte', 'lt', 'lte', 'empty', 'not_empty'], true)
                || !is_string($filter['value'] ?? null) || strlen($filter['value']) > 1000) {
                throw new InvalidArgumentException('Filters need a selected public field, a supported operator and a text value.');
            }
            if (in_array($filter['operator'], ['gt', 'gte', 'lt', 'lte'], true) && (!is_numeric($filter['value']) || !is_finite((float) $filter['value']))) {
                throw new InvalidArgumentException('Numeric filter operators require a finite number.');
            }
            $normalizedFilters[] = ['field' => $filter['field'], 'operator' => $filter['operator'], 'value' => $filter['value']];
        }
        $destinations = $input['destinations'] ?? [];
        if (!is_array($destinations) || !array_is_list($destinations) || count($destinations) > 9) {
            throw new InvalidArgumentException('Use up to nine additional export files.');
        }
        $outputs = [$filename];
        $normalizedDestinations = [];
        foreach ($destinations as $destination) {
            if (!is_array($destination) || !is_string($destination['filename'] ?? null) || !is_string($destination['format'] ?? null)) {
                throw new InvalidArgumentException('Each additional output needs a filename and format.');
            }
            self::assertOutput($destination['filename'], $destination['format']);
            foreach ($outputs as $existing) {
                if ($existing === $destination['filename'] || str_starts_with($existing, $destination['filename'] . '/') || str_starts_with($destination['filename'], $existing . '/')) {
                    throw new InvalidArgumentException('Export output paths must not overlap.');
                }
            }
            $outputs[] = $destination['filename'];
            $normalizedDestinations[] = ['filename' => $destination['filename'], 'format' => $destination['format']];
        }
        if ($mode === 'incremental') {
            $snapshots = array_map(self::snapshotFilename(...), $outputs);
            foreach ($snapshots as $snapshot) {
                self::assertOutput($snapshot, pathinfo($snapshot, PATHINFO_EXTENSION));
                foreach ($outputs as $existing) {
                    if ($snapshot === $existing || str_starts_with($snapshot, $existing . '/') || str_starts_with($existing, $snapshot . '/')) {
                        throw new InvalidArgumentException('Incremental recovery snapshot paths must not overlap configured files.');
                    }
                }
            }
        }
        $approval = $text('approval', 'approved');
        $sortBy = $text('sort_by', 'id');
        $sortDirection = $text('sort_direction', 'asc');
        $nullValues = $text('null_values', 'null');
        $emptyValues = $text('empty_values', 'keep');
        if (!in_array($approval, ['approved', 'all'], true) || !in_array($sortBy, ['id', ...$fields], true)
            || !in_array($sortDirection, ['asc', 'desc'], true) || !in_array($nullValues, ['null', 'empty', 'omit'], true)
            || !in_array($emptyValues, ['keep', 'null', 'omit'], true)) {
            throw new InvalidArgumentException('Invalid approval, sort or empty/null handling option.');
        }
        $dateFrom = $text('date_from', '');
        $dateTo = $text('date_to', '');
        foreach ([$dateFrom, $dateTo] as $date) {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, new \DateTimeZone('UTC'));
            if ($date !== '' && ($parsed === false || $parsed->format('Y-m-d') !== $date)) {
                throw new InvalidArgumentException('Export dates must be valid YYYY-MM-DD dates.');
            }
        }
        if ($dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) {
            throw new InvalidArgumentException('Export start date must not follow the end date.');
        }
        $triggers = $input['triggers'] ?? ['schedule'];
        if (!is_array($triggers) || !array_is_list($triggers) || array_filter($triggers, static fn (mixed $trigger): bool => !is_string($trigger) || !in_array($trigger, ['schedule', 'create', 'approval', 'update', 'delete', 'webhook'], true))) {
            throw new InvalidArgumentException('Invalid export triggers.');
        }
        $debounce = filter_var($input['debounce_seconds'] ?? 60, FILTER_VALIDATE_INT);
        if ($debounce === false || $debounce < 0 || $debounce > 3600) {
            throw new InvalidArgumentException('Debounce must be between 0 and 3600 seconds.');
        }
        $webhookToken = $text('webhook_token_env', '');
        if ($webhookToken !== '' && !preg_match('/^FORMFLOW_EXPORT_WEBHOOK_[A-Z0-9_]+$/D', $webhookToken)) {
            throw new InvalidArgumentException('Webhook token variable must start with FORMFLOW_EXPORT_WEBHOOK_.');
        }
        if (in_array('webhook', $triggers, true) && $webhookToken === '') {
            throw new InvalidArgumentException('Webhook triggers require a token environment variable.');
        }
        $target = $text('target_directory', 'data');
        if ($target !== '') {
            self::assertRelativePath($target);
        }
        $interval = filter_var($input['interval_minutes'] ?? 15, FILTER_VALIDATE_INT);
        if ($interval === false || $interval < 5 || $interval > 10080) {
            throw new InvalidArgumentException('Export interval must be between 5 and 10080 minutes.');
        }
        $cron = $text('cron', '');
        if ($cron !== '') {
            ExportCron::next($cron, time());
        }
        $versionLimit = filter_var($input['version_limit'] ?? 0, FILTER_VALIDATE_INT);
        if ($versionLimit === false || $versionLimit < 0 || $versionLimit > 100) {
            throw new InvalidArgumentException('Retain between 0 and 100 export versions.');
        }
        $deliveries = ExportDestinationConfig::normalize($input['deliveries'] ?? []);
        $repository = $text('repository', '');
        // Credentials belong in the process environment or SSH agent, never in form config.
        if ($repository !== '' && !preg_match('~^(?:https://[a-zA-Z0-9.-]+(?::[0-9]+)?/[a-zA-Z0-9_./-]+|ssh://[a-zA-Z0-9_-]+@[a-zA-Z0-9.-]+(?::[0-9]+)?/[a-zA-Z0-9_./-]+|[a-zA-Z0-9_-]+@[a-zA-Z0-9.-]+:[a-zA-Z0-9_./-]+)$~D', $repository)) {
            throw new InvalidArgumentException('Use an HTTPS or SSH Git URL without embedded tokens or passwords.');
        }
        $branch = $text('branch', 'main');
        if (!preg_match('~^[a-zA-Z0-9][a-zA-Z0-9_/-]*$~D', $branch) || str_contains($branch, '//') || str_ends_with($branch, '/')) {
            throw new InvalidArgumentException('Invalid Git branch. Use letters, numbers, dashes, underscores and single slashes.');
        }
        $tokenEnv = $text('token_env', '');
        if ($tokenEnv !== '' && !preg_match('/^FORMFLOW_GIT_TOKEN_[A-Z0-9_]+$/D', $tokenEnv)) {
            throw new InvalidArgumentException('Token variable must start with FORMFLOW_GIT_TOKEN_ and contain uppercase letters, numbers or underscores.');
        }
        $username = $text('username', 'oauth2');
        if ($username === '') {
            throw new InvalidArgumentException('An HTTPS Git username is required.');
        }
        $commitMessage = $text('commit_message', 'Update {form_id} export ({count} records)');
        if ($commitMessage === '') {
            throw new InvalidArgumentException('A Git commit message is required.');
        }
        return [
            'enabled' => $enabled,
            'fields' => array_values(array_unique($fields)),
            'filename' => $filename,
            'format' => $format,
            'mode' => $mode,
            'mapping' => $mapping,
            'filters' => $normalizedFilters,
            'destinations' => $normalizedDestinations,
            'approval' => $approval,
            'sort_by' => $sortBy,
            'sort_direction' => $sortDirection,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'null_values' => $nullValues,
            'empty_values' => $emptyValues,
            'metadata' => array_key_exists('metadata', $input) ? !empty($input['metadata']) : true,
            'timestamp' => !empty($input['timestamp']),
            'pretty' => !empty($input['pretty']),
            'triggers' => array_values(array_unique($triggers)),
            'debounce_seconds' => $debounce,
            'webhook_token_env' => $webhookToken,
            'interval_minutes' => $interval,
            'cron' => $cron,
            'version_limit' => $versionLimit,
            'deliveries' => $deliveries,
            'repository' => $repository,
            'branch' => $branch,
            'target_directory' => $target,
            'token_env' => $tokenEnv,
            'username' => $username,
            'commit_message' => $commitMessage,
        ];
    }

    public static function snapshotFilename(string $filename): string
    {
        $extension = pathinfo($filename, PATHINFO_EXTENSION);
        return substr($filename, 0, -strlen($extension) - 1) . '.snapshot.' . $extension;
    }

    private static function assertOutput(string $filename, string $format): void
    {
        if (!in_array($format, ['json', 'csv', 'xml', 'jsonl'], true)) {
            throw new InvalidArgumentException('Choose JSON, CSV, XML or JSONL.');
        }
        self::assertRelativePath($filename);
        if (strlen($filename) > 250 || !str_ends_with($filename, '.' . $format)) {
            throw new InvalidArgumentException('Export filename must match its format extension and be at most 250 characters.');
        }
    }

    public static function assertRelativePath(string $path): void
    {
        foreach (explode('/', $path) as $segment) {
            if (!preg_match('/^[a-zA-Z0-9_-][a-zA-Z0-9_.-]*$/D', $segment)) {
                throw new InvalidArgumentException('Export paths must be relative, without hidden directories or traversal.');
            }
        }
    }
}

<?php

declare(strict_types=1);

namespace formflow;

use InvalidArgumentException;

final class ExportConfig
{
    /** @return array{enabled: bool, fields: list<string>, filename: string, interval_minutes: int, repository: string, branch: string, target_directory: string, token_env: string, username: string, commit_message: string} */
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
        $filename = $text('filename', 'entries.json');
        self::assertRelativePath($filename);
        if (!str_ends_with($filename, '.json')) {
            throw new InvalidArgumentException('Export filename must end in .json.');
        }
        $target = $text('target_directory', 'data');
        if ($target !== '') {
            self::assertRelativePath($target);
        }
        $interval = filter_var($input['interval_minutes'] ?? 15, FILTER_VALIDATE_INT);
        if ($interval === false || $interval < 5 || $interval > 10080) {
            throw new InvalidArgumentException('Export interval must be between 5 and 10080 minutes.');
        }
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
            'interval_minutes' => $interval,
            'repository' => $repository,
            'branch' => $branch,
            'target_directory' => $target,
            'token_env' => $tokenEnv,
            'username' => $username,
            'commit_message' => $commitMessage,
        ];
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

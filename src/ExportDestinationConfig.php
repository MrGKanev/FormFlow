<?php

declare(strict_types=1);

namespace formflow;

use InvalidArgumentException;

final class ExportDestinationConfig
{
    /** @return list<array<string, mixed>> */
    public static function normalize(mixed $input): array
    {
        if (!is_array($input) || !array_is_list($input) || count($input) > 10) {
            throw new InvalidArgumentException('Use up to ten additional delivery destinations.');
        }
        $result = [];
        foreach ($input as $destination) {
            if (!is_array($destination)) {
                throw new InvalidArgumentException('Invalid delivery destination.');
            }
            $text = static function (string $key, string $default = '') use ($destination): string {
                $value = $destination[$key] ?? $default;
                if (!is_string($value) || strlen($value) > 1000 || preg_match('/[\x00-\x1F\x7F]/', $value)) {
                    throw new InvalidArgumentException('Invalid delivery setting: ' . $key . '.');
                }
                return trim($value);
            };
            $env = static function (string $key, bool $optional = false) use ($text): string {
                $name = $text($key);
                if (($optional && $name === '') || preg_match('/^FORMFLOW_EXPORT_[A-Z0-9_]+$/D', $name)) {
                    return $name;
                }
                throw new InvalidArgumentException('Delivery credentials and key-file settings must reference FORMFLOW_EXPORT_ environment variables.');
            };
            $type = $text('type');
            $prefix = $text('directory');
            if ($prefix !== '' && !($type === 'sftp' && $prefix === '/')) {
                ExportConfig::assertRelativePath($type === 'sftp' ? ltrim($prefix, '/') : $prefix);
            }
            if ($type === 'git') {
                // Reuse the primary repository's URL, branch and credential validation.
                $git = ExportConfig::normalize(array_intersect_key($destination, array_flip(['repository', 'branch', 'target_directory', 'username', 'token_env', 'commit_message'])));
                if ($git['repository'] === '') {
                    throw new InvalidArgumentException('Additional Git destinations require a repository.');
                }
                $normalized = ['type' => 'git'] + array_intersect_key($git, array_flip(['repository', 'branch', 'target_directory', 'username', 'token_env', 'commit_message']));
            } elseif ($type === 's3') {
                $endpoint = $text('endpoint');
                if (!preg_match('~^https://[a-zA-Z0-9.-]+(?::[0-9]+)?$~D', $endpoint)) {
                    throw new InvalidArgumentException('S3 endpoint must be an HTTPS origin without credentials or a path.');
                }
                $bucket = $text('bucket');
                $region = $text('region', 'us-east-1');
                if (!preg_match('/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/D', $bucket) || !preg_match('/^[a-z0-9-]{1,64}$/D', $region)) {
                    throw new InvalidArgumentException('Invalid S3 bucket or region.');
                }
                $normalized = ['type' => 's3', 'endpoint' => $endpoint, 'bucket' => $bucket, 'region' => $region, 'directory' => $prefix,
                    'access_key_env' => $env('access_key_env'), 'secret_key_env' => $env('secret_key_env'), 'session_token_env' => $env('session_token_env', true)];
            } elseif ($type === 'sftp') {
                $host = $text('host');
                $username = $text('username');
                $port = filter_var($destination['port'] ?? 22, FILTER_VALIDATE_INT);
                if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9.-]*$/D', $host) || !preg_match('/^[a-zA-Z0-9_][a-zA-Z0-9_.-]*$/D', $username)
                    || $port === false || $port < 1 || $port > 65535 || !str_starts_with($prefix, '/') || str_starts_with($prefix, '//')) {
                    throw new InvalidArgumentException('SFTP needs a hostname, username, valid port and absolute target directory.');
                }
                $normalized = ['type' => 'sftp', 'host' => $host, 'username' => $username, 'port' => $port, 'directory' => $prefix,
                    'private_key_env' => $env('private_key_env'), 'known_hosts_env' => $env('known_hosts_env')];
            } elseif ($type === 'cloudflare') {
                $account = $text('account_id');
                $project = $text('project');
                $branch = $text('branch', 'main');
                if (!preg_match('/^[a-f0-9]{32}$/D', $account) || !preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/D', $project)
                    || !preg_match('~^[a-zA-Z0-9][a-zA-Z0-9_/-]{0,99}$~D', $branch) || empty($destination['dedicated_project'])) {
                    throw new InvalidArgumentException('Cloudflare needs a valid account, project, branch and a dedicated data-only Pages project.');
                }
                $normalized = ['type' => 'cloudflare', 'account_id' => $account, 'project' => $project, 'branch' => $branch,
                    'directory' => $prefix, 'token_env' => $env('token_env'), 'dedicated_project' => true];
            } else {
                throw new InvalidArgumentException('Delivery type must be git, s3, sftp or cloudflare.');
            }
            $key = hash('sha256', json_encode($normalized, JSON_THROW_ON_ERROR));
            if (isset($result[$key])) {
                throw new InvalidArgumentException('Duplicate delivery destination.');
            }
            $result[$key] = $normalized;
        }
        return array_values($result);
    }
}

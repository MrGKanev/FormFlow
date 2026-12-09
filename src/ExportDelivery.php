<?php

declare(strict_types=1);

namespace formflow;

use Closure;
use RuntimeException;

final class ExportDelivery
{
    /** @param Closure(string, string, list<string>, array<int, mixed>): array{statusCode: int, body: string|false, error: string}|null $request
     * @param Closure(list<string>, string, array<string, string>): int|null $process */
    public function __construct(private readonly string $root, private readonly ?Closure $request = null, private readonly ?Closure $process = null)
    {
    }

    /** @param array<string, mixed> $target
     * @param array<string, string> $files */
    public function deliver(string $formId, array $target, array $files, int $count): bool
    {
        $target = ExportDestinationConfig::normalize([$target])[0];
        if ($files === []) {
            throw new RuntimeException('No export files to deliver.');
        }
        foreach ($files as $filename => $path) {
            ExportConfig::assertRelativePath($filename);
            if (!is_file($path) || is_link($path)) {
                throw new RuntimeException('Invalid delivery source file.');
            }
        }
        if ($target['type'] === 'git') {
            return (new GitExportSync($this->root))->sync($formId, $target, $files, $count);
        }
        if ($target['type'] === 's3') {
            $this->s3($target, $files);
        } elseif ($target['type'] === 'sftp') {
            $this->sftp($target, $files);
        } else {
            $this->cloudflare($target, $files);
        }
        return true;
    }

    private function secret(string $name): string
    {
        $value = getenv($name) ?: '';
        if ($value === '' || preg_match('/[\r\n\x00]/', $value)) {
            throw new RuntimeException('Required delivery environment setting is unavailable.');
        }
        return $value;
    }

    private function mime(string $filename): string
    {
        return match (pathinfo($filename, PATHINFO_EXTENSION)) {
            'json' => 'application/json', 'jsonl' => 'application/x-ndjson', 'csv' => 'text/csv; charset=utf-8', 'xml' => 'application/xml',
            default => 'application/octet-stream',
        };
    }

    /** @param list<string> $headers
     * @param array<int, mixed> $options
     * @return array{statusCode: int, body: string|false, error: string} */
    private function request(string $url, string $body, array $headers, array $options = []): array
    {
        $options[CURLOPT_FOLLOWLOCATION] = false;
        $options[CURLOPT_SSL_VERIFYPEER] = true;
        $options[CURLOPT_SSL_VERIFYHOST] = 2;
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $options[CURLOPT_PROTOCOLS_STR] = 'https';
        }
        $response = $this->request !== null ? ($this->request)($url, $body, $headers, $options) : CurlHttpClient::post($url, $body, $headers, 60, 10, $options);
        if ($response['body'] === false || $response['statusCode'] < 200 || $response['statusCode'] >= 300) {
            throw new RuntimeException('Remote delivery failed.');
        }
        return $response;
    }

    /** @param array<string, mixed> $target
     * @param array<string, string> $files */
    private function s3(array $target, array $files): void
    {
        if (!defined('CURLOPT_AWS_SIGV4')) {
            throw new RuntimeException('S3 delivery requires cURL AWS signature support.');
        }
        $credentials = $this->secret($target['access_key_env']) . ':' . $this->secret($target['secret_key_env']);
        foreach ($files as $filename => $path) {
            $relative = ($target['directory'] === '' ? '' : $target['directory'] . '/') . $filename;
            $url = $target['endpoint'] . '/' . rawurlencode($target['bucket']) . '/' . implode('/', array_map('rawurlencode', explode('/', $relative)));
            $hash = hash_file('sha256', $path);
            $size = filesize($path);
            if ($hash === false || $size === false) {
                throw new RuntimeException('Cannot inspect S3 export.');
            }
            $handle = fopen($path, 'rb');
            if ($handle === false) {
                throw new RuntimeException('Cannot open S3 export.');
            }
            try {
                $headers = ['Content-Type: ' . $this->mime($filename), 'x-amz-content-sha256: ' . $hash];
                if ($target['session_token_env'] !== '') {
                    $headers[] = 'x-amz-security-token: ' . $this->secret($target['session_token_env']);
                }
                $this->request($url, '', $headers, [CURLOPT_POST => false, CURLOPT_POSTFIELDS => null, CURLOPT_CUSTOMREQUEST => 'PUT', CURLOPT_UPLOAD => true,
                    CURLOPT_INFILE => $handle, CURLOPT_INFILESIZE => $size, CURLOPT_USERPWD => $credentials, CURLOPT_AWS_SIGV4 => 'aws:amz:' . $target['region'] . ':s3']);
            } finally {
                fclose($handle);
            }
        }
    }

    /** @param array<string, mixed> $target
     * @param array<string, string> $files */
    private function sftp(array $target, array $files): void
    {
        $key = $this->secret($target['private_key_env']);
        $knownHosts = $this->secret($target['known_hosts_env']);
        if (!is_file($key) || !is_file($knownHosts) || !is_readable($key) || !is_readable($knownHosts)) {
            throw new RuntimeException('SFTP key or known_hosts file is unavailable.');
        }
        $quote = static fn (string $value): string => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
        $batch = '';
        foreach ($files as $filename => $path) {
            if (preg_match('/[\r\n\x00]/', $path)) {
                throw new RuntimeException('Invalid SFTP local path.');
            }
            $remote = rtrim($target['directory'], '/') . '/' . $filename;
            $directory = '';
            foreach (explode('/', trim(dirname($remote), '/')) as $part) {
                $directory .= '/' . $part;
                $batch .= '-mkdir ' . $quote($directory) . "\n";
            }
            $temporary = $remote . '.formflow-' . bin2hex(random_bytes(6));
            $batch .= 'put ' . $quote($path) . ' ' . $quote($temporary) . "\nchmod 644 " . $quote($temporary) . "\nrename " . $quote($temporary) . ' ' . $quote($remote) . "\n";
        }
        $runtime = $this->root . '/storage/runtime';
        ExportFiles::directory($runtime);
        $batchFile = tempnam($runtime, 'sftp-');
        if ($batchFile === false) {
            throw new RuntimeException('Cannot create SFTP batch.');
        }
        try {
            ExportFiles::write($batchFile, $batch);
            $command = ['sftp', '-oBatchMode=yes', '-oStrictHostKeyChecking=yes', '-oIdentitiesOnly=yes', '-oUserKnownHostsFile=' . $quote($knownHosts), '-i', $key,
                '-P', (string) $target['port'], '-b', $batchFile, $target['username'] . '@' . $target['host']];
            $code = $this->process !== null ? ($this->process)($command, $this->root, getenv()) : ExportProcess::run($command, $this->root, getenv());
            if ($code !== 0) {
                throw new RuntimeException('SFTP delivery failed.');
            }
        } finally {
            unlink($batchFile);
        }
    }

    /** @param array<string, mixed> $target
     * @param array<string, string> $files */
    private function cloudflare(array $target, array $files): void
    {
        $base = 'https://api.cloudflare.com/client/v4';
        $project = '/accounts/' . $target['account_id'] . '/pages/projects/' . $target['project'];
        $token = $this->secret($target['token_env']);
        $manifest = [];
        $assets = [];
        foreach ($files as $filename => $path) {
            // shortcut: cap Pages assets at 8 MiB to bound base64 memory, stream uploads before raising this limit.
            $size = filesize($path);
            $contentHash = hash_file('sha256', $path);
            if ($size === false || $contentHash === false) {
                throw new RuntimeException('Cannot inspect Cloudflare export.');
            }
            if ($size > 8 * 1024 * 1024) {
                throw new RuntimeException('Cloudflare export exceeds the 8 MiB asset limit.');
            }
            $hash = substr(hash('sha256', $contentHash . '.' . pathinfo($filename, PATHINFO_EXTENSION)), 0, 32);
            $manifest['/' . ($target['directory'] === '' ? '' : $target['directory'] . '/') . $filename] = $hash;
            $assets[$hash] = ['filename' => $filename, 'path' => $path];
        }
        $uploadToken = $this->cloudflareRequest($base . $project . '/upload-token', $token, '', [CURLOPT_POST => false, CURLOPT_POSTFIELDS => null, CURLOPT_CUSTOMREQUEST => 'GET'])['result']['jwt'] ?? null;
        if (!is_string($uploadToken) || $uploadToken === '' || preg_match('/[\r\n\x00]/', $uploadToken)) {
            throw new RuntimeException('Cloudflare upload token is unavailable.');
        }
        $hashes = array_keys($assets);
        $missing = $this->cloudflareRequest($base . '/pages/assets/check-missing', $uploadToken, json_encode(['hashes' => $hashes], JSON_THROW_ON_ERROR))['result'] ?? null;
        if (!is_array($missing)) {
            throw new RuntimeException('Invalid Cloudflare asset response.');
        }
        foreach ($assets as $hash => $asset) {
            if (in_array($hash, $missing, true)) {
                $content = file_get_contents($asset['path']);
                if ($content === false) {
                    throw new RuntimeException('Cannot open Cloudflare export.');
                }
                $body = json_encode([['key' => $hash, 'value' => base64_encode($content), 'base64' => true, 'metadata' => ['contentType' => $this->mime($asset['filename'])]]], JSON_THROW_ON_ERROR);
                $this->cloudflareRequest($base . '/pages/assets/upload', $uploadToken, $body);
            }
        }
        $this->cloudflareRequest($base . '/pages/assets/upsert-hashes', $uploadToken, json_encode(['hashes' => $hashes], JSON_THROW_ON_ERROR));
        $this->cloudflareRequest($base . $project . '/deployments', $token, '', [CURLOPT_POSTFIELDS => ['manifest' => json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), 'branch' => $target['branch'], '_headers' => new \CURLStringFile("/*\n  Access-Control-Allow-Origin: *\n  X-Content-Type-Options: nosniff\n", '_headers', 'text/plain')]]);
    }

    /** @param array<int, mixed> $options
     * @return array<string, mixed> */
    private function cloudflareRequest(string $url, string $token, string $body, array $options = []): array
    {
        $response = $this->request($url, $body, ['Authorization: Bearer ' . $token, ...(is_array($options[CURLOPT_POSTFIELDS] ?? null) ? [] : ['Content-Type: application/json'])], $options);
        $data = json_decode((string) $response['body'], true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($data) || ($data['success'] ?? false) !== true) {
            throw new RuntimeException('Cloudflare delivery failed.');
        }
        return $data;
    }
}

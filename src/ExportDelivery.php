<?php

declare(strict_types=1);

namespace formflow;

use Closure;
use RuntimeException;

final class ExportDelivery
{
    /** @param Closure(string, string, list<string>, array<int, mixed>): array{statusCode: int, body: string|false, error: string}|null $request
     * @param Closure(list<string>, string, array<string, string>): int|null $process
     * @param Closure(): int|null $now Unix time used for S3 request signing (tests only) */
    public function __construct(private readonly string $root, private readonly ?Closure $request = null, private readonly ?Closure $process = null, private readonly ?Closure $now = null)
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

    /** @param array<string, mixed> $target */
    public function test(array $target): string
    {
        $target = ExportDestinationConfig::normalize([$target])[0];
        if ($target['type'] === 'git') {
            (new GitExportSync($this->root))->test($target);
            return 'Git branch is readable. Write access is checked during synchronization.';
        }
        if ($target['type'] === 'sftp') {
            $this->sftpBatch($target, "pwd\n");
            return 'SFTP authentication and host key verified. Target write access is checked during synchronization.';
        }
        if ($target['type'] === 's3') {
            $path = '/' . rawurlencode($target['bucket']);
            $this->request($target['endpoint'] . $path, '', $this->s3Headers($target, 'HEAD', $path, hash('sha256', '')), [
                CURLOPT_POST => false, CURLOPT_POSTFIELDS => null, CURLOPT_CUSTOMREQUEST => 'HEAD', CURLOPT_NOBODY => true,
            ]);
            return 'S3 bucket is readable. Object write access is checked during synchronization.';
        }
        $this->cloudflareRequest('https://api.cloudflare.com/client/v4/accounts/' . $target['account_id'] . '/pages/projects/' . $target['project'],
            $this->secret($target['token_env']), '', [CURLOPT_POST => false, CURLOPT_POSTFIELDS => null, CURLOPT_CUSTOMREQUEST => 'GET']);
        return 'Cloudflare Pages project is readable. Deployment access is checked during synchronization.';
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

    /**
     * Signed request headers (AWS Signature V4, computed in PHP so no libcurl signing
     * support is needed and the secret key never reaches cURL options).
     *
     * @param array<string, mixed> $target
     * @return list<string>
     */
    private function s3Headers(array $target, string $method, string $path, string $payloadHash): array
    {
        $accessKey = $this->secret($target['access_key_env']);
        $secretKey = $this->secret($target['secret_key_env']);
        $timestamp = $this->now !== null ? ($this->now)() : Clock::nowTimestamp();
        $host = (string) parse_url($target['endpoint'], PHP_URL_HOST);
        $port = parse_url($target['endpoint'], PHP_URL_PORT);
        if (is_int($port) && $port !== 443) {
            $host .= ':' . $port;
        }
        $signed = ['host' => $host, 'x-amz-content-sha256' => $payloadHash, 'x-amz-date' => gmdate('Ymd\THis\Z', $timestamp)];
        if ($target['session_token_env'] !== '') {
            $signed['x-amz-security-token'] = $this->secret($target['session_token_env']);
        }
        $headers = ['Host: ' . $host];
        foreach ($signed as $name => $value) {
            if ($name !== 'host') {
                $headers[] = $name . ': ' . $value;
            }
        }
        $headers[] = 'Authorization: ' . AwsSigV4::authorization($method, $path, $signed, $payloadHash, $target['region'], 's3', $accessKey, $secretKey, $timestamp);

        return $headers;
    }

    /** @param array<string, mixed> $target
     * @param array<string, string> $files */
    private function s3(array $target, array $files): void
    {
        foreach ($files as $filename => $path) {
            $relative = ($target['directory'] === '' ? '' : $target['directory'] . '/') . $filename;
            $objectPath = '/' . rawurlencode($target['bucket']) . '/' . implode('/', array_map('rawurlencode', explode('/', $relative)));
            $url = $target['endpoint'] . $objectPath;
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
                $headers = ['Content-Type: ' . $this->mime($filename), ...$this->s3Headers($target, 'PUT', $objectPath, $hash)];
                $this->request($url, '', $headers, [CURLOPT_POST => false, CURLOPT_POSTFIELDS => null, CURLOPT_CUSTOMREQUEST => 'PUT', CURLOPT_UPLOAD => true,
                    CURLOPT_INFILE => $handle, CURLOPT_INFILESIZE => $size]);
            } finally {
                fclose($handle);
            }
        }
    }

    /** @param array<string, mixed> $target
     * @param array<string, string> $files */
    private function sftp(array $target, array $files): void
    {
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
        $this->sftpBatch($target, $batch);
    }

    /** @param array<string, mixed> $target */
    private function sftpBatch(array $target, string $batch): void
    {
        $key = $this->secret($target['private_key_env']);
        $knownHosts = $this->secret($target['known_hosts_env']);
        if (!is_file($key) || !is_file($knownHosts) || !is_readable($key) || !is_readable($knownHosts)) {
            throw new RuntimeException('SFTP key or known_hosts file is unavailable.');
        }
        $quote = static fn (string $value): string => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
        $runtime = $this->root . '/storage/runtime';
        ExportFiles::directory($runtime, $this->root);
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
            $size = filesize($path);
            $contentHash = hash_file('sha256', $path);
            if ($size === false || $contentHash === false) {
                throw new RuntimeException('Cannot inspect Cloudflare export.');
            }
            if ($size > 25 * 1024 * 1024) {
                throw new RuntimeException('Cloudflare export exceeds the Cloudflare Pages 25 MiB asset limit.');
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
                $this->cloudflareUpload($base . '/pages/assets/upload', $uploadToken, $hash, $asset['path'], $this->mime($asset['filename']));
            }
        }
        $this->cloudflareRequest($base . '/pages/assets/upsert-hashes', $uploadToken, json_encode(['hashes' => $hashes], JSON_THROW_ON_ERROR));
        $this->cloudflareRequest($base . $project . '/deployments', $token, '', [CURLOPT_POSTFIELDS => ['manifest' => json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), 'branch' => $target['branch'], '_headers' => new \CURLStringFile("/*\n  Access-Control-Allow-Origin: *\n  X-Content-Type-Options: nosniff\n", '_headers', 'text/plain')]]);
    }

    private function cloudflareUpload(string $url, string $token, string $hash, string $path, string $mime): void
    {
        $body = tmpfile();
        $source = fopen($path, 'rb');
        if ($body === false || $source === false) {
            if (is_resource($body)) { fclose($body); }
            if (is_resource($source)) { fclose($source); }
            throw new RuntimeException('Cannot open Cloudflare upload stream.');
        }
        try {
            $prefix = '[{"key":' . json_encode($hash, JSON_THROW_ON_ERROR) . ',"value":"';
            if (fwrite($body, $prefix) !== strlen($prefix)) {
                throw new RuntimeException('Cannot write Cloudflare upload stream.');
            }
            $filter = stream_filter_append($body, 'convert.base64-encode', STREAM_FILTER_WRITE);
            if ($filter === false) {
                throw new RuntimeException('Cannot encode Cloudflare upload.');
            }
            $copied = stream_copy_to_stream($source, $body);
            if (!stream_filter_remove($filter) || $copied !== filesize($path)) {
                throw new RuntimeException('Cannot stream Cloudflare asset.');
            }
            $suffix = '","base64":true,"metadata":{"contentType":' . json_encode($mime, JSON_THROW_ON_ERROR) . '}}]';
            if (fwrite($body, $suffix) !== strlen($suffix) || !fflush($body)) {
                throw new RuntimeException('Cannot finish Cloudflare upload stream.');
            }
            $size = ftell($body);
            if ($size === false || !rewind($body)) {
                throw new RuntimeException('Cannot rewind Cloudflare upload stream.');
            }
            $this->cloudflareRequest($url, $token, '', [CURLOPT_POST => false, CURLOPT_POSTFIELDS => null, CURLOPT_CUSTOMREQUEST => 'POST',
                CURLOPT_UPLOAD => true, CURLOPT_INFILE => $body, CURLOPT_INFILESIZE => $size]);
        } finally {
            fclose($source);
            fclose($body);
        }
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

<?php

declare(strict_types=1);

namespace formflow\Tests;

use formflow\ExportDelivery;
use formflow\ExportDestinationConfig;
use formflow\FormExportService;
use formflow\SqliteSubmissionRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ExportDeliveryTest extends TestCase
{
    private string $root;
    private array $files;

    protected function setUp(): void
    {
        $directory = sys_get_temp_dir() . '/formflow-delivery-' . bin2hex(random_bytes(6));
        mkdir($directory);
        $this->root = (string) realpath($directory);
        file_put_contents($this->root . '/entries.json', '{"name":"Public"}');
        file_put_contents($this->root . '/key', 'example-key');
        file_put_contents($this->root . '/hosts', 'example-known-hosts');
        $this->files = ['entries.json' => $this->root . '/entries.json'];
        foreach (['ACCESS' => 'example-access', 'SECRET' => 'example-secret', 'TOKEN' => 'example-token', 'KEY' => $this->root . '/key', 'HOSTS' => $this->root . '/hosts'] as $key => $value) {
            putenv('FORMFLOW_EXPORT_TEST_' . $key . '=' . $value);
        }
    }

    protected function tearDown(): void
    {
        foreach (['ACCESS', 'SECRET', 'TOKEN', 'KEY', 'HOSTS'] as $key) {
            putenv('FORMFLOW_EXPORT_TEST_' . $key);
        }
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    private function s3(string $host = 'storage.example.com'): array
    {
        return ['type' => 's3', 'endpoint' => 'https://' . $host, 'bucket' => 'public-data', 'region' => 'us-east-1', 'directory' => 'catalog', 'access_key_env' => 'FORMFLOW_EXPORT_TEST_ACCESS', 'secret_key_env' => 'FORMFLOW_EXPORT_TEST_SECRET'];
    }

    public function testS3StreamsOnlyExportFileWithSigV4HeadersAndStrictTls(): void
    {
        $called = 0;
        $delivery = new ExportDelivery($this->root, function (string $url, string $body, array $headers, array $options) use (&$called): array {
            $called++;
            $hash = hash_file('sha256', $this->files['entries.json']);
            self::assertSame('https://storage.example.com/public-data/catalog/entries.json', $url);
            self::assertSame('PUT', $options[CURLOPT_CUSTOMREQUEST]);
            self::assertArrayNotHasKey(CURLOPT_USERPWD, $options, 'Credentials must not be handed to cURL.');
            self::assertArrayNotHasKey(CURLOPT_AWS_SIGV4, $options, 'Signing is done in PHP, not by libcurl.');
            self::assertTrue($options[CURLOPT_SSL_VERIFYPEER]);
            self::assertFalse($options[CURLOPT_FOLLOWLOCATION]);
            self::assertContains('x-amz-content-sha256: ' . $hash, $headers);
            self::assertContains('x-amz-date: 20130524T000000Z', $headers);
            self::assertContains('Host: storage.example.com', $headers);
            $expected = \formflow\AwsSigV4::authorization('PUT', '/public-data/catalog/entries.json', [
                'host' => 'storage.example.com', 'x-amz-content-sha256' => $hash, 'x-amz-date' => '20130524T000000Z',
            ], $hash, 'us-east-1', 's3', 'example-access', 'example-secret', 1369353600);
            self::assertContains('Authorization: ' . $expected, $headers);
            self::assertStringNotContainsString('example-secret', implode("\n", $headers));
            self::assertSame('{"name":"Public"}', stream_get_contents($options[CURLOPT_INFILE]));
            return ['statusCode' => 200, 'body' => '', 'error' => ''];
        }, now: static fn (): int => 1369353600);
        self::assertTrue($delivery->deliver('directory', $this->s3(), $this->files, 1));
        self::assertSame(1, $called);
    }

    public function testS3SignsNonDefaultPortAndSessionToken(): void
    {
        $target = ['endpoint' => 'https://minio.example.com:9000', 'directory' => 'a/c', 'session_token_env' => 'FORMFLOW_EXPORT_TEST_TOKEN'] + $this->s3();
        $seen = null;
        $delivery = new ExportDelivery($this->root, function (string $url, string $body, array $headers) use (&$seen): array {
            $seen = [$url, $headers];
            return ['statusCode' => 200, 'body' => '', 'error' => ''];
        }, now: static fn (): int => 1369353600);

        $delivery->deliver('directory', $target, $this->files, 1);

        self::assertSame('https://minio.example.com:9000/public-data/a/c/entries.json', $seen[0]);
        self::assertContains('Host: minio.example.com:9000', $seen[1]);
        self::assertContains('x-amz-security-token: example-token', $seen[1]);
        self::assertNotEmpty(preg_grep('~SignedHeaders=host;x-amz-content-sha256;x-amz-date;x-amz-security-token,~', $seen[1]));
    }

    public function testSftpUsesKnownHostsAndAtomicRemoteRename(): void
    {
        $called = 0;
        $delivery = new ExportDelivery($this->root, process: function (array $command, string $root, array $environment) use (&$called): int {
            $called++;
            self::assertSame('sftp', $command[0]);
            self::assertContains('-oStrictHostKeyChecking=yes', $command);
            self::assertContains('-oBatchMode=yes', $command);
            $batchFile = $command[array_search('-b', $command, true) + 1];
            $batch = file_get_contents($batchFile);
            self::assertStringContainsString('put "' . $this->files['entries.json'] . '" "/srv/data/entries.json.formflow-', $batch);
            self::assertStringContainsString('rename "/srv/data/entries.json.formflow-', $batch);
            self::assertStringContainsString('" "/srv/data/entries.json"', $batch);
            self::assertStringNotContainsString('example-secret', $batch);
            return 0;
        });
        self::assertTrue($delivery->deliver('directory', ['type' => 'sftp', 'host' => 'example.com', 'username' => 'publisher', 'directory' => '/srv/data', 'private_key_env' => 'FORMFLOW_EXPORT_TEST_KEY', 'known_hosts_env' => 'FORMFLOW_EXPORT_TEST_HOSTS'], $this->files, 1));
        self::assertSame(1, $called);
        self::assertSame([], glob($this->root . '/storage/runtime/sftp-*'));
    }

    public function testCloudflareDirectUploadUsesTemporaryTokenAndPublicOnlyManifest(): void
    {
        $calls = [];
        $hashes = [];
        $delivery = new ExportDelivery($this->root, function (string $url, string $body, array $headers, array $options) use (&$calls, &$hashes): array {
            $calls[] = $url;
            $result = null;
            if (str_ends_with($url, '/upload-token')) {
                self::assertSame('GET', $options[CURLOPT_CUSTOMREQUEST]);
                self::assertContains('Authorization: Bearer example-token', $headers);
                $result = ['jwt' => 'temporary-upload-token'];
            } elseif (str_ends_with($url, '/check-missing')) {
                self::assertContains('Authorization: Bearer temporary-upload-token', $headers);
                $hashes = json_decode($body, true)['hashes'];
                $result = $hashes;
            } elseif (str_ends_with($url, '/upload')) {
                rewind($options[CURLOPT_INFILE]);
                $asset = json_decode((string) stream_get_contents($options[CURLOPT_INFILE]), true)[0];
                self::assertSame('{"name":"Public"}', base64_decode($asset['value']));
                self::assertSame($hashes[0], $asset['key']);
            } elseif (str_ends_with($url, '/deployments')) {
                self::assertContains('Authorization: Bearer example-token', $headers);
                self::assertSame(['/data/entries.json' => $hashes[0]], json_decode($options[CURLOPT_POSTFIELDS]['manifest'], true));
                self::assertStringContainsString('Access-Control-Allow-Origin: *', $options[CURLOPT_POSTFIELDS]['_headers']->data);
            }
            return ['statusCode' => 200, 'body' => json_encode(['success' => true, 'result' => $result]), 'error' => ''];
        });
        self::assertTrue($delivery->deliver('directory', ['type' => 'cloudflare', 'account_id' => str_repeat('a', 32), 'project' => 'public-directory', 'branch' => 'main', 'directory' => 'data', 'dedicated_project' => true, 'token_env' => 'FORMFLOW_EXPORT_TEST_TOKEN'], $this->files, 1));
        self::assertCount(5, $calls);
    }

    public function testConnectionTestUsesReadOnlyRequests(): void
    {
        $seen = [];
        $delivery = new ExportDelivery($this->root, function (string $url, string $body, array $headers, array $options) use (&$seen): array {
            $seen[] = [$url, $options[CURLOPT_CUSTOMREQUEST]];
            return ['statusCode' => 200, 'body' => json_encode(['success' => true, 'result' => []]), 'error' => ''];
        });
        self::assertStringContainsString('S3 bucket is readable', $delivery->test($this->s3()));
        self::assertStringContainsString('Cloudflare Pages project is readable', $delivery->test(['type' => 'cloudflare', 'account_id' => str_repeat('a', 32), 'project' => 'public-directory', 'branch' => 'main', 'directory' => '', 'dedicated_project' => true, 'token_env' => 'FORMFLOW_EXPORT_TEST_TOKEN']));
        self::assertSame([['https://storage.example.com/public-data', 'HEAD'], ['https://api.cloudflare.com/client/v4/accounts/' . str_repeat('a', 32) . '/pages/projects/public-directory', 'GET']], $seen);
    }

    public function testSftpConnectionTestOnlyRunsPwd(): void
    {
        $batch = null;
        $delivery = new ExportDelivery($this->root, process: function (array $command) use (&$batch): int {
            $batch = file_get_contents($command[array_search('-b', $command, true) + 1]);
            return 0;
        });
        $message = $delivery->test(['type' => 'sftp', 'host' => 'example.com', 'username' => 'publisher', 'directory' => '/srv/data', 'private_key_env' => 'FORMFLOW_EXPORT_TEST_KEY', 'known_hosts_env' => 'FORMFLOW_EXPORT_TEST_HOSTS']);
        self::assertSame("pwd\n", $batch);
        self::assertStringContainsString('SFTP authentication', $message);
    }

    public function testCloudflareRejectsAssetsOverTheLimitBeforeUploading(): void
    {
        $handle = fopen($this->files['entries.json'], 'r+b');
        ftruncate($handle, 25 * 1024 * 1024 + 1);
        fclose($handle);
        $uploads = 0;
        $delivery = new ExportDelivery($this->root, function (string $url) use (&$uploads): array {
            str_ends_with($url, '/upload') && $uploads++;
            return ['statusCode' => 200, 'body' => json_encode(['success' => true, 'result' => ['jwt' => 'x']]), 'error' => ''];
        });
        $this->expectException(RuntimeException::class);
        try {
            $delivery->deliver('directory', ['type' => 'cloudflare', 'account_id' => str_repeat('a', 32), 'project' => 'public-directory', 'branch' => 'main', 'directory' => '', 'dedicated_project' => true, 'token_env' => 'FORMFLOW_EXPORT_TEST_TOKEN'], $this->files, 1);
        } finally {
            self::assertSame(0, $uploads);
        }
    }

    public function testPartialFailureRetriesOnlyUnacknowledgedDestinations(): void
    {
        $calls = [];
        $fail = true;
        $delivery = new ExportDelivery($this->root, function (string $url) use (&$calls, &$fail): array {
            $host = parse_url($url, PHP_URL_HOST);
            $calls[$host] = ($calls[$host] ?? 0) + 1;
            return ['statusCode' => $host === 'second.example.com' && $fail ? 500 : 200, 'body' => 'server-secret', 'error' => ''];
        });
        $repository = new SqliteSubmissionRepository(':memory:');
        $id = $repository->create('directory', ['name' => 'Public'], null);
        $repository->setApproval($id, 'approved');
        $service = new FormExportService($this->root, $repository, $delivery);
        $config = ['enabled' => true, 'fields' => ['name'], 'deliveries' => [$this->s3('first.example.com'), $this->s3('second.example.com')]];
        $failed = $service->run('directory', $config, true);
        self::assertSame('failed', $failed['result']);
        self::assertCount(2, $failed['destinations']);
        self::assertCount(1, array_filter($failed['destinations'], static fn (array $target): bool => isset($target['last_success'])));
        self::assertCount(1, array_filter($failed['destinations'], static fn (array $target): bool => !empty($target['error'])));
        self::assertStringNotContainsString('server-secret', json_encode($failed));
        $fail = false;
        self::assertSame('pushed', $service->run('directory', $config, true)['result']);
        self::assertSame(['first.example.com' => 1, 'second.example.com' => 2], $calls);
        self::assertSame('unchanged', $service->run('directory', $config, true)['result']);
        self::assertSame(['first.example.com' => 1, 'second.example.com' => 2], $calls);
    }

    public function testS3HeadFailuresNeverExposeCredentials(): void
    {
        foreach ([403, 500] as $status) {
            $calls = 0;
            $delivery = new ExportDelivery($this->root, function (string $url, string $body, array $headers, array $options) use ($status, &$calls): array {
                $calls++;
                self::assertSame('HEAD', $options[CURLOPT_CUSTOMREQUEST]);
                self::assertArrayNotHasKey(CURLOPT_USERPWD, $options);
                self::assertNotEmpty(preg_grep('~^Authorization: AWS4-HMAC-SHA256 Credential=example-access/\d{8}/us-east-1/s3/aws4_request,SignedHeaders=host;x-amz-content-sha256;x-amz-date,Signature=[a-f0-9]{64}$~', $headers));
                self::assertStringNotContainsString('example-secret', implode("\n", $headers));
                return ['statusCode' => $status, 'body' => 'example-access example-secret', 'error' => 'example-secret'];
            });
            try {
                $delivery->test($this->s3());
                self::fail('Failed HEAD must throw.');
            } catch (RuntimeException $exception) {
                self::assertSame('Remote delivery failed.', $exception->getMessage());
                self::assertStringNotContainsString('example-access', $exception->getMessage());
                self::assertStringNotContainsString('example-secret', $exception->getMessage());
            }
            self::assertSame(1, $calls);
        }
    }

    public function testCloudflareUploadsOnlyMissingHashesFromMultipleFiles(): void
    {
        file_put_contents($this->root . '/second.json', '{"name":"Second"}');
        $files = $this->files + ['second.json' => $this->root . '/second.json'];
        $hashes = [];
        foreach ($files as $name => $path) {
            $hashes[] = substr(hash('sha256', hash_file('sha256', $path) . '.json'), 0, 32);
        }
        $uploads = [];
        $seen = [];
        $delivery = new ExportDelivery($this->root, function (string $url, string $body, array $headers, array $options) use ($hashes, &$uploads, &$seen): array {
            $seen[] = basename($url);
            $result = [];
            if (str_ends_with($url, '/upload-token')) {
                $result = ['jwt' => 'upload-token'];
            } elseif (str_ends_with($url, '/check-missing')) {
                self::assertSame($hashes, json_decode($body, true)['hashes']);
                $result = [$hashes[1]];
            } elseif (str_ends_with($url, '/upload')) {
                $uploads = [...$uploads, ...json_decode(stream_get_contents($options[CURLOPT_INFILE]), true)];
            } elseif (str_ends_with($url, '/deployments')) {
                self::assertSame(['/entries.json' => $hashes[0], '/second.json' => $hashes[1]], json_decode($options[CURLOPT_POSTFIELDS]['manifest'], true));
            }
            return ['statusCode' => 200, 'body' => json_encode(['success' => true, 'result' => $result]), 'error' => ''];
        });
        self::assertTrue($delivery->deliver('directory', ['type' => 'cloudflare', 'account_id' => str_repeat('a', 32), 'project' => 'public-directory', 'dedicated_project' => true, 'token_env' => 'FORMFLOW_EXPORT_TEST_TOKEN'], $files, 2));
        self::assertSame(['upload-token', 'check-missing', 'upload', 'upsert-hashes', 'deployments'], $seen);
        self::assertSame([$hashes[1]], array_column($uploads, 'key'));
        self::assertSame(file_get_contents($files['second.json']), base64_decode($uploads[0]['value'], true));
    }

    public function testSftpFailureRemovesTemporaryBatchAndUsesGenericError(): void
    {
        $batchFile = null;
        $delivery = new ExportDelivery($this->root, process: function (array $command) use (&$batchFile): int {
            $batchFile = $command[array_search('-b', $command, true) + 1];
            self::assertFileExists($batchFile);
            self::assertSame($this->root . '/storage/runtime', dirname($batchFile));
            self::assertStringContainsString('put ', file_get_contents($batchFile));
            return 1;
        });
        try {
            $delivery->deliver('directory', ['type' => 'sftp', 'host' => 'example.com', 'username' => 'publisher', 'directory' => '/srv/data', 'private_key_env' => 'FORMFLOW_EXPORT_TEST_KEY', 'known_hosts_env' => 'FORMFLOW_EXPORT_TEST_HOSTS'], $this->files, 1);
            self::fail('SFTP failure must throw.');
        } catch (RuntimeException $exception) {
            self::assertSame('SFTP delivery failed.', $exception->getMessage());
        }
        self::assertNotNull($batchFile);
        self::assertFileDoesNotExist($batchFile);
        self::assertSame([], glob($this->root . '/storage/runtime/sftp-*'));
    }

    public static function unsafeTargets(): iterable
    {
        yield [[['type' => 'git', 'repository' => 'file:///secret']]];
        yield [[['type' => 's3', 'endpoint' => 'https://token@storage.example.com', 'bucket' => 'bucket']]];
        yield [[['type' => 'sftp', 'host' => '-oProxyCommand=evil', 'username' => 'user', 'directory' => '/data']]];
        yield [[['type' => 'sftp', 'host' => 'example.com', 'username' => 'user', 'directory' => '/data/../secret']]];
        yield [[['type' => 'cloudflare', 'account_id' => str_repeat('a', 32), 'project' => 'site', 'token_env' => 'FORMFLOW_EXPORT_TEST_TOKEN']]];
        yield [[['type' => 'unknown']]];
    }

    #[DataProvider('unsafeTargets')]
    public function testUnsafeDestinationsAreRejected(array $targets): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ExportDestinationConfig::normalize($targets);
    }
}

<?php

declare(strict_types=1);

namespace formflow\Tests;

use formflow\ExportDestinationConfig;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExportDestinationConfigTest extends TestCase
{
    public function testEmptyListIsValid(): void
    {
        $this->assertSame([], ExportDestinationConfig::normalize([]));
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidShapes(): iterable
    {
        yield 'not an array' => ['s3'];
        yield 'null' => [null];
        yield 'associative' => [['a' => ['type' => 'git']]];
        yield 'destination is a string' => [['git']];
        yield 'eleven destinations' => [array_fill(0, 11, ['type' => 'unknown'])];
    }

    #[DataProvider('invalidShapes')]
    public function testInvalidShapesAreRejected(mixed $input): void
    {
        $this->expectException(InvalidArgumentException::class);
        ExportDestinationConfig::normalize($input);
    }

    /** @return array<string, mixed> */
    private static function s3(array $override = []): array
    {
        return $override + [
            'type' => 's3', 'endpoint' => 'https://s3.example.com', 'bucket' => 'my-bucket',
            'access_key_env' => 'FORMFLOW_EXPORT_KEY', 'secret_key_env' => 'FORMFLOW_EXPORT_SECRET',
        ];
    }

    public function testS3IsNormalizedWithDefaults(): void
    {
        $result = ExportDestinationConfig::normalize([self::s3(['bucket' => '  my-bucket  ', 'directory' => 'data/exports'])]);

        $this->assertSame([[
            'type' => 's3', 'endpoint' => 'https://s3.example.com', 'bucket' => 'my-bucket', 'region' => 'us-east-1',
            'directory' => 'data/exports', 'access_key_env' => 'FORMFLOW_EXPORT_KEY',
            'secret_key_env' => 'FORMFLOW_EXPORT_SECRET', 'session_token_env' => '',
        ]], $result);
    }

    public function testS3AcceptsPortedEndpointAndOptionalSessionToken(): void
    {
        $result = ExportDestinationConfig::normalize([self::s3(['endpoint' => 'https://minio.local:9000', 'session_token_env' => 'FORMFLOW_EXPORT_TOKEN'])]);

        $this->assertSame('https://minio.local:9000', $result[0]['endpoint']);
        $this->assertSame('FORMFLOW_EXPORT_TOKEN', $result[0]['session_token_env']);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidS3(): iterable
    {
        yield 'http endpoint' => [['endpoint' => 'http://s3.example.com']];
        yield 'endpoint with path' => [['endpoint' => 'https://s3.example.com/bucket']];
        yield 'endpoint with credentials' => [['endpoint' => 'https://user:pw@s3.example.com']];
        yield 'uppercase bucket' => [['bucket' => 'MyBucket']];
        yield 'short bucket' => [['bucket' => 'a']];
        yield 'bad region' => [['region' => 'US_EAST']];
        yield 'plain secret instead of env name' => [['secret_key_env' => 'AWS_SECRET']];
        yield 'lowercase env name' => [['access_key_env' => 'formflow_export_key']];
        yield 'env with trailing newline' => [['access_key_env' => "FORMFLOW_EXPORT_KEY\n"]];
        yield 'traversal in directory' => [['directory' => '../outside']];
        yield 'absolute directory' => [['directory' => '/etc']];
        yield 'control character' => [['bucket' => "my-bucket\x00"]];
        yield 'oversized value' => [['directory' => str_repeat('a', 1001)]];
        yield 'non-string value' => [['bucket' => ['x']]];
    }

    /** @param array<string, mixed> $override */
    #[DataProvider('invalidS3')]
    public function testInvalidS3SettingsAreRejected(array $override): void
    {
        $this->expectException(InvalidArgumentException::class);
        ExportDestinationConfig::normalize([self::s3($override)]);
    }

    public function testSftpAcceptsRootAndAbsoluteDirectories(): void
    {
        $base = ['type' => 'sftp', 'host' => 'files.example.com', 'username' => 'deploy',
            'private_key_env' => 'FORMFLOW_EXPORT_KEY', 'known_hosts_env' => 'FORMFLOW_EXPORT_HOSTS'];

        $root = ExportDestinationConfig::normalize([$base + ['directory' => '/']]);
        $nested = ExportDestinationConfig::normalize([$base + ['directory' => '/srv/data', 'port' => '2222']]);

        $this->assertSame('/', $root[0]['directory']);
        $this->assertSame(22, $root[0]['port']);
        $this->assertSame(2222, $nested[0]['port']);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidSftp(): iterable
    {
        yield 'port zero' => [['port' => 0]];
        yield 'port too high' => [['port' => 65536]];
        yield 'port not numeric' => [['port' => 'ssh']];
        yield 'relative directory' => [['directory' => 'data']];
        yield 'double slash directory' => [['directory' => '//data']];
        yield 'username starts with dash' => [['username' => '-oProxy']];
        yield 'host with space' => [['host' => 'a b']];
        yield 'missing known hosts' => [['known_hosts_env' => '']];
    }

    /** @param array<string, mixed> $override */
    #[DataProvider('invalidSftp')]
    public function testInvalidSftpSettingsAreRejected(array $override): void
    {
        $this->expectException(InvalidArgumentException::class);
        ExportDestinationConfig::normalize([$override + ['type' => 'sftp', 'host' => 'files.example.com', 'username' => 'deploy',
            'directory' => '/data', 'private_key_env' => 'FORMFLOW_EXPORT_KEY', 'known_hosts_env' => 'FORMFLOW_EXPORT_HOSTS']]);
    }

    public function testCloudflareRequiresDedicatedProjectFlag(): void
    {
        $destination = ['type' => 'cloudflare', 'account_id' => str_repeat('a', 32), 'project' => 'data-site', 'token_env' => 'FORMFLOW_EXPORT_CF'];

        $ok = ExportDestinationConfig::normalize([$destination + ['dedicated_project' => '1']]);
        $this->assertSame('main', $ok[0]['branch']);
        $this->assertTrue($ok[0]['dedicated_project']);

        $this->expectException(InvalidArgumentException::class);
        ExportDestinationConfig::normalize([$destination]);
    }

    public function testCloudflareRejectsUppercaseAccountAndBadProject(): void
    {
        foreach ([['account_id' => str_repeat('A', 32)], ['account_id' => 'short'], ['project' => 'Bad_Project'], ['branch' => '-bad']] as $override) {
            try {
                ExportDestinationConfig::normalize([$override + ['type' => 'cloudflare', 'account_id' => str_repeat('a', 32),
                    'project' => 'data-site', 'token_env' => 'FORMFLOW_EXPORT_CF', 'dedicated_project' => true]]);
                $this->fail('Expected rejection for ' . json_encode($override));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testGitDestinationRequiresRepositoryAndKeepsOnlyKnownKeys(): void
    {
        $result = ExportDestinationConfig::normalize([['type' => 'git', 'repository' => 'git@example.com:site.git', 'unexpected' => 'x']]);

        $this->assertSame('git', $result[0]['type']);
        $this->assertArrayNotHasKey('unexpected', $result[0]);

        $this->expectException(InvalidArgumentException::class);
        ExportDestinationConfig::normalize([['type' => 'git']]);
    }

    public function testDuplicateDestinationsAreRejectedButDifferentOnesPass(): void
    {
        $this->assertCount(2, ExportDestinationConfig::normalize([self::s3(), self::s3(['bucket' => 'other-bucket'])]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Duplicate');
        ExportDestinationConfig::normalize([self::s3(), self::s3(['bucket' => ' my-bucket '])]);
    }

    public function testExactlyTenDestinationsAreAllowed(): void
    {
        $list = [];
        for ($i = 0; $i < 10; $i++) {
            $list[] = self::s3(['bucket' => 'bucket-' . $i]);
        }

        $this->assertCount(10, ExportDestinationConfig::normalize($list));
    }
}

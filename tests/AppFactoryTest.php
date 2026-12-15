<?php

declare(strict_types=1);

namespace formflow\Tests;

use formflow\AppFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AppFactoryTest extends TestCase
{
    private const ENV = ['DATABASE_PATH', 'IP_HASH_SECRET', 'ADMIN_PASSWORD_HASH', 'MAILER_DSN', 'SMTP_HOST', 'SMTP_PORT',
        'SMTP_ENCRYPTION', 'SMTP_USERNAME', 'SMTP_PASSWORD'];

    /** @var array<string, string|false> */
    private array $savedEnv = [];
    private string $root;

    protected function setUp(): void
    {
        foreach (self::ENV as $name) {
            $this->savedEnv[$name] = getenv($name);
            putenv($name);
        }
        $this->root = sys_get_temp_dir() . '/formflow-factory-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/config', 0700, true);
        mkdir($this->root . '/storage', 0700, true);
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        unset($_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_CF_CONNECTING_IP']);
        foreach (glob($this->root . '/{config,storage}/*', GLOB_BRACE) ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->root . '/config');
        rmdir($this->root . '/storage');
        rmdir($this->root);
    }

    private function factory(): AppFactory
    {
        return new AppFactory($this->root);
    }

    public function testDatabasePathDefaultsToStorageUnderTheRoot(): void
    {
        $this->assertSame($this->root . '/storage/submissions.sqlite', $this->factory()->databasePath());
    }

    public function testRelativeDatabasePathIsAnchoredAtRootAndAbsoluteIsKept(): void
    {
        putenv('DATABASE_PATH=data//db.sqlite');
        $this->assertSame($this->root . '/data//db.sqlite', $this->factory()->databasePath());

        putenv('DATABASE_PATH=/var/lib/formflow/db.sqlite');
        $this->assertSame('/var/lib/formflow/db.sqlite', $this->factory()->databasePath());
    }

    public function testDatabaseFileExistsReflectsTheFilesystem(): void
    {
        $this->assertFalse($this->factory()->databaseFileExists());

        touch($this->root . '/storage/submissions.sqlite');
        $this->assertTrue($this->factory()->databaseFileExists());
        unlink($this->root . '/storage/submissions.sqlite');
    }

    public function testIpHashSecretIsHashedAndNeverReturnedRaw(): void
    {
        putenv('IP_HASH_SECRET=1234567890123456');

        $this->assertSame(hash('sha256', '1234567890123456'), $this->factory()->ipHashSecret());
    }

    public function testIpHashSecretFallsBackToAdminPasswordHash(): void
    {
        putenv('ADMIN_PASSWORD_HASH=$2y$10$abcdefghijklmnopqrstuv');

        $this->assertSame(hash('sha256', '$2y$10$abcdefghijklmnopqrstuv'), $this->factory()->ipHashSecret());
    }

    public function testMissingIpHashSecretFailsClosed(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('IP_HASH_SECRET must be configured');

        $this->factory()->ipHashSecret();
    }

    public function testClientIpIgnoresForwardedHeadersWithoutTrustedProxies(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.10';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.1';

        $this->assertSame('203.0.113.10', $this->factory()->clientIp([]));
    }

    public function testClientIpUsesForwardedForOnlyByDefaultForTrustedProxy(): void
    {
        $_SERVER['REMOTE_ADDR'] = '10.0.0.2';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.1';
        $_SERVER['HTTP_CF_CONNECTING_IP'] = '192.0.2.99';

        $this->assertSame('198.51.100.1', $this->factory()->clientIp(['trusted_proxies' => ['10.0.0.0/8']]));
        $this->assertSame('192.0.2.99', $this->factory()->clientIp([
            'trusted_proxies' => ['10.0.0.0/8'],
            'trusted_ip_headers' => ['HTTP_CF_CONNECTING_IP'],
        ]));
    }

    public function testClientIpDropsEmptyProxyEntries(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.10';

        $this->assertSame('203.0.113.10', $this->factory()->clientIp(['trusted_proxies' => ['', null, 0]]));
    }

    public function testSecurityReturnsConfigArrayOrEmptyWhenNotAnArray(): void
    {
        file_put_contents($this->root . '/config/security.php', "<?php return ['blocked_ips' => ['1.2.3.4']];");
        $this->assertSame(['blocked_ips' => ['1.2.3.4']], $this->factory()->security());
    }

    public function testFormsAreNormalizedAndStoredFormsAreMerged(): void
    {
        file_put_contents($this->root . '/config/forms.php', "<?php return ['contact' => ['recipient' => 'hello@example.com']];");

        $forms = $this->factory()->forms();

        $this->assertSame(['contact'], array_keys($forms));
        $this->assertSame('hello@example.com', $forms['contact']['recipient']);
    }

    public function testNonStringFormIdsAreRejected(): void
    {
        file_put_contents($this->root . '/config/forms.php', "<?php return [['recipient' => 'hello@example.com']];");

        $this->expectException(\InvalidArgumentException::class);
        $this->factory()->forms();
    }

    public function testFormConfigThatIsNotAnArrayIsRejected(): void
    {
        file_put_contents($this->root . '/config/forms.php', "<?php return ['contact' => 'oops'];");

        $this->expectException(\InvalidArgumentException::class);
        $this->factory()->forms();
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function mailerCases(): iterable
    {
        yield 'nothing configured disables mail' => [[], 'null://null'];
        yield 'advanced dsn wins' => [['MAILER_DSN' => ' smtp://x:y@mail:25 ', 'SMTP_HOST' => 'ignored'], 'smtp://x:y@mail:25'];
        yield 'default tls' => [['SMTP_HOST' => 'smtp.example.com'], 'smtp://smtp.example.com:587?require_tls=1'];
        yield 'ssl uses smtps' => [['SMTP_HOST' => 'smtp.example.com', 'SMTP_PORT' => '465', 'SMTP_ENCRYPTION' => 'SSL'], 'smtps://smtp.example.com:465'];
        yield 'none disables auto tls' => [['SMTP_HOST' => 'mail', 'SMTP_PORT' => '25', 'SMTP_ENCRYPTION' => 'none'], 'smtp://mail:25?auto_tls=0'];
        yield 'credentials are url encoded' => [
            ['SMTP_HOST' => 'mail', 'SMTP_USERNAME' => 'us@er', 'SMTP_PASSWORD' => 'p:a/ss@'],
            'smtp://us%40er:p%3Aa%2Fss%40@mail:587?require_tls=1',
        ];
    }

    /** @param array<string, string> $env */
    #[DataProvider('mailerCases')]
    public function testMailerDsnIsBuiltFromEnvironment(array $env, string $expected): void
    {
        foreach ($env as $name => $value) {
            putenv($name . '=' . $value);
        }
        $method = new \ReflectionMethod(AppFactory::class, 'mailerDsn');

        $this->assertSame($expected, $method->invoke($this->factory()));
    }

    public function testUploadDirectoryLivesInsideStorage(): void
    {
        $this->assertSame($this->root . '/storage/uploads', $this->factory()->uploadDirectory());
    }
}

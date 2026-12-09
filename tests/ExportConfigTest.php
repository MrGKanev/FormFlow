<?php

declare(strict_types=1);

namespace formflow\Tests;

use formflow\ExportConfig;
use formflow\FormConfigValidator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExportConfigTest extends TestCase
{
    public static function unsafeConfigs(): iterable
    {
        yield [['enabled' => true]];
        yield [['commit_message' => '']];
        yield [['username' => '']];
        yield [['fields' => ['name', '*']]];
        yield [['filename' => '../config.json']];
        yield [['filename' => 'data/.git/config.json']];
        yield [['filename' => '/data.json']];
        yield [['filename' => 'data.php']];
        yield [['target_directory' => '.git']];
        yield [['target_directory' => 'foo/../data']];
        yield [['repository' => 'https://secret@github.com/org/repo.git']];
        yield [['repository' => '/var/www/html']];
        yield [['repository' => 'file:///secret']];
        yield [['repository' => 'ext::sh -c command']];
        yield [['repository' => "git@example.com:repo.git\ncommand"]];
        yield [['branch' => '--upload-pack=secret']];
        yield [['branch' => 'main/../private']];
        yield [['token_env' => 'SMTP_PASSWORD']];
        yield [['interval_minutes' => 0]];
        yield [['interval_minutes' => '5abc']];
        yield [['fields' => ['object' => 'name']]];
    }

    #[DataProvider('unsafeConfigs')]
    public function testRejectsUnsafeConfig(array $config): void
    {
        $this->expectException(InvalidArgumentException::class);
        ExportConfig::normalize($config);
    }

    public function testNormalizationPreservesOptionalExportAndDefaultsToDisabled(): void
    {
        $legacy = FormConfigValidator::normalize('contact', ['recipient' => 'admin@example.com']);
        self::assertFalse($legacy['export']['enabled']);
        $config = ExportConfig::normalize(['enabled' => true, 'fields' => ['name'], 'repository' => 'https://git.example.com/team/site.git', 'token_env' => 'FORMFLOW_GIT_TOKEN_SITE']);
        $normalized = FormConfigValidator::normalize('contact', ['recipient' => 'admin@example.com', 'export' => $config]);
        self::assertSame($config, $normalized['export']);
    }
}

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
        yield [['format' => 'yaml']];
        yield [['format' => 'csv', 'filename' => 'entries.json']];
        yield [['fields' => ['name'], 'mapping' => ['email' => 'public_email']]];
        yield [['fields' => ['name', 'title'], 'mapping' => ['title' => 'name']]];
        yield [['fields' => ['name'], 'mapping' => ['name' => '<script>']]];
        yield [['fields' => ['name'], 'filters' => [['field' => 'email', 'operator' => 'eq', 'value' => 'secret']]]];
        yield [['fields' => ['name'], 'filters' => [['field' => 'name', 'operator' => 'sql', 'value' => 'drop']]]];
        yield [['fields' => ['name'], 'filters' => [['field' => 'name', 'operator' => 'gt', 'value' => 'NaN']]]];
        yield [['fields' => ['name'], 'sort_by' => 'email']];
        yield [['date_from' => '2026-02-31']];
        yield [['date_from' => '2026-12-01', 'date_to' => '2026-01-01']];
        yield [['destinations' => [['format' => 'json', 'filename' => 'entries.json']]]];
        yield [['destinations' => [['format' => 'csv', 'filename' => 'entries.json/entries.csv']]]];
        yield [['triggers' => ['other']]];
        yield [['triggers' => ['webhook']]];
        yield [['webhook_token_env' => 'SMTP_PASSWORD']];
        yield [['debounce_seconds' => -1]];
        yield [['null_values' => 'expose']];
        yield [['cron' => '0 0 30 2 *']];
        yield [['version_limit' => -1]];
        yield [['version_limit' => 101]];
        yield [['deliveries' => [['type' => 's3', 'endpoint' => 'https://storage.example.com', 'bucket' => 'public-data', 'access_key_env' => 'SMTP_PASSWORD']]]];
    }

    #[DataProvider('unsafeConfigs')]
    public function testRejectsUnsafeConfig(array $config): void
    {
        $this->expectException(InvalidArgumentException::class);
        ExportConfig::normalize($config);
    }

    public function testIncrementalSnapshotCannotOverlapConfiguredOutput(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Incremental recovery snapshot paths must not overlap configured files.');
        ExportConfig::normalize(['mode' => 'incremental', 'filename' => 'a.json', 'destinations' => [['format' => 'json', 'filename' => 'a.snapshot.json']]]);
    }

    public function testIncrementalRejectsExtensionlessHiddenAndTraversalFilenames(): void
    {
        foreach (['entries', '.entries.json', 'data/.entries.json', '../entries.json', 'data/../entries.json'] as $filename) {
            try {
                ExportConfig::normalize(['mode' => 'incremental', 'filename' => $filename]);
                self::fail('Unsafe filename accepted: ' . $filename);
            } catch (InvalidArgumentException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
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

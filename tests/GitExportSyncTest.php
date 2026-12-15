<?php

declare(strict_types=1);

namespace formflow\Tests;

use formflow\GitExportSync;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Failure paths of GitExportSync that never reach a remote. */
final class GitExportSyncTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/formflow-gitsync-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/storage', 0700, true);
    }

    protected function tearDown(): void
    {
        putenv('FORMFLOW_GIT_TOKEN_MISSING');
        $this->remove($this->root);
    }

    private function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->remove($path . '/' . $entry);
            }
        }
        rmdir($path);
    }

    public function testConnectionTestRequiresARepository(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Configure a repository first.');

        (new GitExportSync($this->root))->test(['repository' => '']);
    }

    public function testSyncRequiresARepositoryAndCreatesNoCheckout(): void
    {
        try {
            (new GitExportSync($this->root))->sync('contact', ['repository' => ''], 'file.json', 1);
            $this->fail('Expected a RuntimeException.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Configure a repository first.', $exception->getMessage());
        }

        $this->assertDirectoryDoesNotExist($this->root . '/storage/export-git');
    }

    public function testMissingTokenEnvironmentVariableFailsBeforeRunningGit(): void
    {
        putenv('FORMFLOW_GIT_TOKEN_MISSING');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('token environment variable is missing');

        (new GitExportSync($this->root))->test([
            'repository' => 'git@example.com:site.git',
            'token_env' => 'FORMFLOW_GIT_TOKEN_MISSING',
        ]);
    }

    public function testAskpassHelperIsPrivateAndHoldsNoSecrets(): void
    {
        try {
            (new GitExportSync($this->root))->test([
                'repository' => 'git@example.com:site.git',
                'token_env' => 'FORMFLOW_GIT_TOKEN_MISSING',
            ]);
        } catch (RuntimeException) {
            // Expected: the token variable is intentionally absent.
        }

        $helper = $this->root . '/storage/runtime/export-auth/askpass';
        $this->assertFileExists($helper);
        $this->assertSame(0700, fileperms($helper) & 0777);
        $this->assertStringNotContainsString('token_env', (string) file_get_contents($helper));
    }

    public function testTokenVariableOutsideTheAllowedPrefixIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new GitExportSync($this->root))->test(['repository' => 'git@example.com:site.git', 'token_env' => 'HOME']);
    }
}

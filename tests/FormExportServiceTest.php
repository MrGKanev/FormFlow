<?php

declare(strict_types=1);

namespace formflow\Tests;

use formflow\ExportConfig;
use formflow\FormExportService;
use formflow\GitExportSync;
use formflow\SqliteSubmissionRepository;
use PDO;
use PHPUnit\Framework\TestCase;

final class FormExportServiceTest extends TestCase
{
    private string $root;
    private SqliteSubmissionRepository $submissions;
    private FormExportService $service;

    protected function setUp(): void
    {
        $directory = sys_get_temp_dir() . '/formflow-export-' . bin2hex(random_bytes(6));
        mkdir($directory, 0700);
        $this->root = (string) realpath($directory);
        $this->submissions = new SqliteSubmissionRepository($this->root . '/submissions.sqlite');
        $this->service = new FormExportService($this->root, $this->submissions);
    }

    protected function tearDown(): void
    {
        putenv('FORMFLOW_GIT_SSH_COMMAND');
        putenv('FORMFLOW_TEST_REMOTE');
        putenv('FORMFLOW_GIT_TOKEN_TEST');
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    private function config(array $overrides = []): array
    {
        return ExportConfig::normalize($overrides + ['enabled' => true, 'fields' => ['name', 'website', 'document', 'missing'], 'filename' => 'catalog/entries.json']);
    }

    private function approve(string $name = 'Example'): int
    {
        $id = $this->submissions->create('directory', [
            'name' => $name, 'website' => 'https://example.com', 'email' => 'private@example.com',
            'document' => ['type' => 'upload', 'relative_path' => '/secret/file'],
        ], 'private-ip-hash');
        $this->submissions->setApproval($id, 'approved');
        return $id;
    }

    public function testAllowlistApprovalAndDeterminism(): void
    {
        $this->approve('Unicode България');
        $pending = $this->submissions->create('directory', ['name' => 'pending'], null);
        $this->submissions->markReviewed($pending);
        $rejected = $this->approve('rejected');
        $this->submissions->setApproval($rejected, 'rejected');
        $blocked = $this->submissions->create('directory', ['name' => 'blocked'], null, 'blocked_spam');
        $this->submissions->setApproval($blocked, 'approved');
        $other = $this->submissions->create('other', ['name' => 'other form'], null);
        $this->submissions->setApproval($other, 'approved');
        $state = $this->service->run('directory', $this->config());
        self::assertSame('exported', $state['result']);
        $output = $this->root . '/' . $state['output'];
        $content = file_get_contents($output);
        $json = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(1, $json['total_records']);
        self::assertSame([['name' => 'Unicode България', 'website' => 'https://example.com', 'document' => null, 'missing' => null]], $json['entries']);
        self::assertStringNotContainsString('private', $content);
        self::assertStringNotContainsString('/secret', $content);
        $again = $this->service->run('directory', $this->config());
        self::assertSame('unchanged', $again['result']);
        self::assertSame($state['checksum'], $again['checksum']);
        self::assertSame($content, file_get_contents($output));
        self::assertSame('not_due', $this->service->run('directory', $this->config(), scheduled: true)['result']);
    }

    public function testUpdatesRejectionsAndDeletionsReachFullSnapshot(): void
    {
        $id = $this->approve();
        $config = $this->config(['fields' => ['name']]);
        $state = $this->service->run('directory', $config);
        $pdo = new PDO('sqlite:' . $this->root . '/submissions.sqlite');
        $pdo->exec("UPDATE submissions SET payload = '{\"name\":\"updated\"}' WHERE id = $id");
        $this->service->run('directory', $config);
        self::assertStringContainsString('updated', file_get_contents($this->root . '/' . $state['output']));
        $this->submissions->setApproval($id, 'rejected');
        self::assertSame(0, $this->service->run('directory', $config)['record_count']);
        $this->submissions->setApproval($id, 'approved');
        self::assertSame(1, $this->service->run('directory', $config)['record_count']);
        $this->submissions->delete($id);
        self::assertSame(0, $this->service->run('directory', $config)['record_count']);
    }

    public function testInvalidPayloadPreservesLastExportAndSchedulesRetry(): void
    {
        $id = $this->approve();
        $config = $this->config();
        $state = $this->service->run('directory', $config);
        $path = $this->root . '/' . $state['output'];
        $before = file_get_contents($path);
        $pdo = new PDO('sqlite:' . $this->root . '/submissions.sqlite');
        $pdo->exec("UPDATE submissions SET payload = 'invalid-json-secret' WHERE id = $id");
        $failed = $this->service->run('directory', $config);
        self::assertSame('failed', $failed['result']);
        self::assertSame(1, $failed['failures']);
        self::assertGreaterThan(time(), $failed['next_run']);
        self::assertSame($before, file_get_contents($path));
        self::assertSame($state['last_export'], $failed['last_export']);
        self::assertStringNotContainsString('invalid-json-secret', json_encode($failed));
    }

    public function testSymlinkCannotOverwritePrivateFile(): void
    {
        $config = $this->config(['filename' => 'entries.json']);
        $this->approve();
        $state = $this->service->run('directory', $config);
        $path = $this->root . '/' . $state['output'];
        unlink($path);
        file_put_contents($this->root . '/secret', 'keep');
        symlink($this->root . '/secret', $path);
        self::assertSame('failed', $this->service->run('directory', $config)['result']);
        self::assertSame('keep', file_get_contents($this->root . '/secret'));
    }

    public function testDisabledAndOverlappingJobsDoNotRun(): void
    {
        self::assertSame('disabled', $this->service->run('directory', [])['result']);
        $this->service->status('directory');
        $path = $this->root . '/storage/runtime/exports/' . hash('sha256', 'directory') . '/job.lock';
        $lock = fopen($path, 'c');
        flock($lock, LOCK_EX);
        try {
            self::assertSame('busy', $this->service->run('directory', $this->config())['result']);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function testPreviewIsBoundedAndUsesSamePrivacyRules(): void
    {
        for ($i = 0; $i < 25; $i++) {
            $this->approve();
        }
        $preview = $this->service->preview('directory', $this->config());
        self::assertCount(20, json_decode($preview, true)['entries']);
        self::assertStringNotContainsString('private@example.com', $preview);
        self::assertStringNotContainsString('relative_path', $preview);
    }

    private function git(array $arguments): string
    {
        $process = proc_open(['git', ...$arguments], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $error);
        return trim($output);
    }

    private function remote(): string
    {
        $remote = $this->root . '/remote.git';
        $seed = $this->root . '/seed';
        $this->git(['init', '--bare', $remote]);
        $this->git(['init', '-b', 'main', $seed]);
        file_put_contents($seed . '/index.html', '<h1>Static site</h1>');
        $this->git(['-C', $seed, 'add', 'index.html']);
        $this->git(['-C', $seed, '-c', 'user.name=Test', '-c', 'user.email=test@example.com', 'commit', '-m', 'Initial']);
        $this->git(['-C', $seed, 'push', $remote, 'main']);
        $script = $this->root . '/ssh-test';
        file_put_contents($script, <<<'SH'
#!/bin/sh
unset GIT_CONFIG_PARAMETERS GIT_CONFIG_COUNT
case "$*" in
*git-upload-pack*) exec git-upload-pack "$FORMFLOW_TEST_REMOTE" ;;
*git-receive-pack*) exec git-receive-pack "$FORMFLOW_TEST_REMOTE" ;;
*) exit 1 ;;
esac
SH);
        chmod($script, 0700);
        putenv('FORMFLOW_GIT_SSH_COMMAND=' . $script);
        putenv('FORMFLOW_TEST_REMOTE=' . $remote);
        return $remote;
    }

    public function testHttpsCredentialsAreProvidedByAskpassWithoutBeingStored(): void
    {
        $this->remote();
        putenv('FORMFLOW_GIT_TOKEN_TEST=example-test-token');
        $config = $this->config(['repository' => 'git@example.com:site.git', 'token_env' => 'FORMFLOW_GIT_TOKEN_TEST', 'username' => 'directory-owner']);
        (new GitExportSync($this->root))->test($config);
        $helper = $this->root . '/storage/runtime/export-auth/askpass';
        self::assertStringNotContainsString('example-test-token', file_get_contents($helper));
        self::assertSame(0700, fileperms($helper) & 0777);
        $environment = array_merge(getenv(), ['FORMFLOW_EXPORT_TOKEN' => 'example-test-token', 'FORMFLOW_EXPORT_USERNAME' => 'directory-owner']);
        foreach (['Username for https://example.com' => 'directory-owner', 'Password for https://example.com' => 'example-test-token'] as $prompt => $expected) {
            $process = proc_open([$helper, $prompt], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
            self::assertIsResource($process);
            self::assertSame($expected, trim(stream_get_contents($pipes[1])));
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process));
        }
        self::assertStringNotContainsString('example-test-token', json_encode($config));
    }

    public function testGitSyncOnlyGeneratedFileSkipsUnchangedAndRetriesRejectedPush(): void
    {
        $remote = $this->remote();
        $config = $this->config(['repository' => 'git@example.com:site.git', 'fields' => ['name']]);
        (new GitExportSync($this->root))->test($config);
        $this->approve();
        self::assertSame('pushed', $this->service->run('directory', $config, true)['result']);
        self::assertSame('data/catalog/entries.json', $this->git(['--git-dir=' . $remote, 'diff-tree', '--no-commit-id', '--name-only', '-r', 'main']));
        $head = $this->git(['--git-dir=' . $remote, 'rev-parse', 'main']);
        self::assertSame('unchanged', $this->service->run('directory', $config, true)['result']);
        self::assertSame($head, $this->git(['--git-dir=' . $remote, 'rev-parse', 'main']));
        $hook = $remote . '/hooks/pre-receive';
        file_put_contents($hook, "#!/bin/sh\necho 'secret-token' >&2\nexit 1\n");
        chmod($hook, 0700);
        $this->approve('new entry');
        $failed = $this->service->run('directory', $config, true);
        self::assertSame('failed', $failed['result']);
        self::assertStringNotContainsString('secret-token', json_encode($failed));
        self::assertSame(2, json_decode(file_get_contents($this->root . '/' . $failed['output']), true)['total_records']);
        self::assertSame($head, $this->git(['--git-dir=' . $remote, 'rev-parse', 'main']));
        unlink($hook);
        self::assertSame('pushed', $this->service->run('directory', $config, true)['result']);
        self::assertSame(2, json_decode($this->git(['--git-dir=' . $remote, 'show', 'main:data/catalog/entries.json']), true)['total_records']);
        self::assertSame("data/catalog/entries.json\nindex.html", $this->git(['--git-dir=' . $remote, 'ls-tree', '-r', '--name-only', 'main']));
    }
}

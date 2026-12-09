<?php

declare(strict_types=1);

namespace formflow;

use RuntimeException;

final class GitExportSync
{
    public function __construct(private readonly string $root)
    {
    }

    /** @param array<string, mixed> $config */
    public function test(array $config): void
    {
        $config = ExportConfig::normalize($config);
        if ($config['repository'] === '') {
            throw new RuntimeException('Configure a repository first.');
        }
        $this->git($config, ['ls-remote', '--exit-code', '--heads', $config['repository'], 'refs/heads/' . $config['branch']]);
    }

    /** @param array<string, mixed> $config
     * @param string|array<string, string> $file */
    public function sync(string $formId, array $config, string|array $file, int $count): bool
    {
        $config = ExportConfig::normalize($config);
        if ($config['repository'] === '') {
            throw new RuntimeException('Configure a repository first.');
        }
        $parent = $this->root . '/storage/export-git/' . hash('sha256', $formId . "\0" . $config['repository'] . "\0" . $config['branch']);
        ExportFiles::directory($parent);
        if (!is_dir($parent . '/.git')) {
            $this->git($config, ['init', $parent]);
        }
        if (is_link($parent) || !is_dir($parent . '/.git') || is_link($parent . '/.git')) {
            throw new RuntimeException('Invalid export Git checkout.');
        }
        $this->git($config, ['config', 'remote.origin.url', $config['repository']], $parent);
        $this->git($config, ['fetch', '--depth=1', '--no-tags', 'origin', $config['branch']], $parent);
        // Rebuild a rejected local commit from the remote head; never force push.
        $this->git($config, ['checkout', '--force', '--detach', 'FETCH_HEAD'], $parent);
        $files = is_string($file) ? [$config['filename'] => $file] : $file;
        $relativePaths = [];
        foreach ($files as $filename => $source) {
            $relative = ($config['target_directory'] === '' ? '' : $config['target_directory'] . '/') . $filename;
            $destination = ExportFiles::path($parent, $relative);
            ExportFiles::copy($source, $destination);
            $relativePaths[] = $relative;
        }
        if ($relativePaths === []) {
            throw new RuntimeException('No export files to synchronize.');
        }
        $this->git($config, ['add', '--', ...$relativePaths], $parent);
        $changed = $this->git($config, ['diff', '--cached', '--quiet', '--exit-code', '--', ...$relativePaths], $parent, true);
        if ($changed === 0) {
            return false;
        }
        $message = strtr($config['commit_message'], ['{form_id}' => $formId, '{count}' => (string) $count, '{date}' => gmdate('Y-m-d')]);
        $this->git($config, ['-c', 'user.name=FormFlow', '-c', 'user.email=formflow@localhost', 'commit', '--no-gpg-sign', '--only', '-m', $message, '--', ...$relativePaths], $parent);
        $this->git($config, ['push', 'origin', 'HEAD:refs/heads/' . $config['branch']], $parent);
        return true;
    }

    /** @param array<string, mixed> $config
     * @param list<string> $arguments */
    private function git(array $config, array $arguments, ?string $directory = null, bool $allowDifference = false): int
    {
        $runtime = $this->root . '/storage/runtime/export-auth';
        ExportFiles::directory($runtime);
        $askpass = ExportFiles::path($runtime, 'askpass');
        if (!is_file($askpass)) {
            ExportFiles::write($askpass, "#!/bin/sh\ncase \"\$1\" in\n*sername*) printf '%s\\n' \"\$FORMFLOW_EXPORT_USERNAME\" ;;\n*) printf '%s\\n' \"\$FORMFLOW_EXPORT_TOKEN\" ;;\nesac\n");
        }
        chmod($askpass, 0700);
        $environment = getenv();
        foreach (array_keys($environment) as $key) {
            if (str_starts_with($key, 'GIT_')) {
                unset($environment[$key]);
            }
        }
        $token = $config['token_env'] === '' ? '' : (getenv($config['token_env']) ?: '');
        if ($config['token_env'] !== '' && $token === '') {
            throw new RuntimeException('Configured Git token environment variable is missing.');
        }
        $environment['GIT_TERMINAL_PROMPT'] = '0';
        $environment['GIT_ASKPASS'] = $askpass;
        $environment['FORMFLOW_EXPORT_TOKEN'] = $token;
        $environment['FORMFLOW_EXPORT_USERNAME'] = $config['username'];
        $environment['GIT_SSH_COMMAND'] = getenv('FORMFLOW_GIT_SSH_COMMAND') ?: 'ssh -oBatchMode=yes -oStrictHostKeyChecking=yes';
        $environment['GIT_CONFIG_NOSYSTEM'] = '1';
        $environment['GIT_CONFIG_GLOBAL'] = '/dev/null';
        $command = ['git', '-c', 'core.hooksPath=/dev/null', '-c', 'protocol.file.allow=never', '-c', 'credential.helper=', '-c', 'core.attributesFile=/dev/null'];
        if ($directory !== null) {
            $command = [...$command, '-C', $directory];
        }
        $process = proc_open([...$command, ...$arguments], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->root, $environment);
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start Git.');
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $deadline = microtime(true) + 60;
        try {
            do {
                // Discard remote output: it can contain credentials or private repository data.
                fread($pipes[1], 8192);
                fread($pipes[2], 8192);
                $status = proc_get_status($process);
                if (!$status['running']) {
                    $code = $status['exitcode'];
                    break;
                }
                if (microtime(true) >= $deadline) {
                    proc_terminate($process, 9);
                    throw new RuntimeException('Git operation timed out.');
                }
                usleep(10000);
            } while (true);
        } finally {
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
        }
        if ($code !== 0 && !($allowDifference && $code === 1)) {
            throw new RuntimeException('Git operation failed. Check repository access, branch, SSH host keys and network connectivity.');
        }
        return $code;
    }
}

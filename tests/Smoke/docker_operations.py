#!/usr/bin/env python3
"""Verify the production image with isolated volumes and no outbound mail."""

import argparse
import json
import subprocess
import time
import uuid


def run(arguments, expected=0):
    result = subprocess.run(arguments, text=True, capture_output=True, timeout=45)
    if result.returncode != expected:
        raise RuntimeError(
            f"{arguments[:5]}: expected exit {expected}, got {result.returncode}\n"
            f"{result.stdout}{result.stderr}"
        )
    return result.stdout


def require(condition, message):
    if not condition:
        raise RuntimeError(message)


def verify(image):
    suffix = uuid.uuid4().hex[:12]
    container = "formflow-smoke-" + suffix
    worker = "formflow-worker-" + suffix
    volumes = ["formflow-storage-" + suffix, "formflow-config-" + suffix, "formflow-backup-" + suffix]

    def php(code, *arguments):
        return run(["docker", "exec", container, "php", "-r", code, *arguments])

    def cli(*arguments, expected=0):
        return run(
            ["docker", "exec", container, "php", "bin/formflow", *arguments],
            expected,
        )

    def wait_ready():
        check = """
$context = stream_context_create(['http' => ['timeout' => 2]]);
$body = @file_get_contents('http://127.0.0.1/health?format=json', false, $context);
exit(str_contains((string) $body, '"status":"ok"') ? 0 : 1);
"""
        deadline = time.monotonic() + 20
        while time.monotonic() < deadline:
            result = subprocess.run(
                ["docker", "exec", container, "php", "-r", check],
                capture_output=True,
                timeout=5,
            )
            if result.returncode == 0:
                return
            time.sleep(0.1)
        raise RuntimeError("Container health check did not become ready")

    def api(token, status_code, healthy=None, path="/api/delivery-status"):
        php(r"""
$headers = '';
$handle = curl_init('http://127.0.0.1' . $argv[4]);
curl_setopt_array($handle, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 5,
    CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $argv[1]],
    CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$headers): int {
        $headers .= $line;
        return strlen($line);
    },
]);
$body = curl_exec($handle);
$code = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
$response = json_decode((string) $body, true, flags: JSON_THROW_ON_ERROR);
$valid = $code === (int) $argv[2] && str_contains(strtolower($headers), 'cache-control: no-store');
if ($argv[3] !== 'none') {
    $valid = $valid && ($response['healthy'] ?? null) === ($argv[3] === 'true');
}
if (!$valid) {
    fwrite(STDERR, 'Unexpected API response: ' . $code . ' ' . $body);
}
exit($valid ? 0 : 1);
""", token, str(status_code), "none" if healthy is None else str(healthy).lower(), path)

    try:
        run([
            "docker", "run", "-d", "--name", container,
            "--read-only", "--security-opt", "no-new-privileges:true",
            "--tmpfs", "/tmp", "--tmpfs", "/var/run/apache2",
            "--tmpfs", "/var/lock/apache2",
            "-v", volumes[0] + ":/var/www/html/storage",
            "-v", volumes[1] + ":/var/www/html/config", image,
        ])
        wait_ready()
        php("file_put_contents('.env', \"APP_ENV=production\\nANALYTICS_API_TOKEN=smoke-analytics\\n\");")
        api('wrong-token', 401, path='/api/analytics')
        api('smoke-analytics', 503, path='/api/analytics')
        php("exit(is_file('storage/submissions.sqlite') ? 1 : 0);")
        php(r"""
require 'vendor/autoload.php';
$environment = "APP_ENV=production\nMAILER_DSN=null://null\nMAIL_FROM=no-reply@example.test\n"
    . "MAIL_DELIVERY_MODE=queue\nOPERATIONS_API_TOKEN=smoke-token\nANALYTICS_API_TOKEN=smoke-analytics\nIP_HASH_SECRET=smoke-secret\n";
if (file_put_contents('.env', $environment) !== strlen($environment) || !is_readable('.env')) {
    throw new RuntimeException('Persistent environment symlink is not writable/readable.');
}
$submissions = new \formflow\SqliteSubmissionRepository('storage/submissions.sqlite');
$submissions->create('smoke', ['message' => 'operation smoke'], null, 'pending_mail');
$forms = new \formflow\SqliteFormRepository('storage/submissions.sqlite');
$forms->create('smoke', ['recipient' => 'recipient@example.test', 'allowed_origins' => ['https://example.test']]);
file_put_contents('storage/uploads/smoke.txt', 'smoke-upload');
""")
        status = json.loads(cli("delivery:status", expected=1))
        require(not status["healthy"] and status["mail"]["pending"] == 1, "Missing pending-mail alert")
        api("wrong-token", 401)
        api("smoke-token", 503, False)
        cli("mail:work")
        status = json.loads(cli("delivery:status"))
        require(
            status["healthy"] and status["mail"]["last_success"]
            and status["mail"]["last_summary"]["sent"] == 1,
            "Mail delivery or successful heartbeat missing",
        )
        cli("backup:create", "--output=/tmp/smoke-backup.tar")
        cli("backup:restore", "--input=/tmp/smoke-backup.tar", "--target=/tmp/restored")
        restored = json.loads(cli("delivery:status", "--root=/tmp/restored"))
        require(restored["healthy"] and restored["mail"]["pending"] == 0, "Restore status failed")
        php("exit(file_get_contents('/tmp/restored/storage/uploads/smoke.txt') === 'smoke-upload' ? 0 : 1);")
        api("smoke-token", 200, True)
        api("smoke-analytics", 200, path="/api/analytics")
        # Exercise real CLI retry state with a composition failure on the null
        # mailer, so this test never contacts an external SMTP service.
        php(r"""
require 'vendor/autoload.php';
$environment = file_get_contents('.env');
file_put_contents('.env', str_replace('MAIL_FROM=no-reply@example.test', 'MAIL_FROM=invalid', $environment)
    . "MAIL_MAX_ATTEMPTS=5\n");
(new \formflow\SqliteSubmissionRepository('storage/submissions.sqlite'))
    ->create('smoke', ['message' => 'bounded retry smoke'], null, 'pending_mail');
""")
        require('pending=1' in cli('mail:work'), 'Transport failure was not scheduled')
        require('attempted=0' in cli('mail:work'), 'Worker ignored the future retry time')
        for attempt in range(2, 6):
            php("$pdo = new PDO('sqlite:storage/submissions.sqlite'); "
                "$pdo->exec(\"UPDATE submissions SET mail_next_attempt_at = '2000-01-01T00:00:00+00:00' WHERE status = 'failed'\");")
            summary = cli('mail:work', expected=1 if attempt == 5 else 0)
            require(('failed=1' if attempt == 5 else 'pending=1') in summary, 'Unexpected retry outcome')
        state = json.loads(php("$pdo = new PDO('sqlite:storage/submissions.sqlite'); "
                              "echo json_encode($pdo->query(\"SELECT mail_attempts, mail_retryable, mail_next_attempt_at FROM submissions WHERE status = 'failed'\")->fetch(PDO::FETCH_ASSOC));"))
        require(state['mail_attempts'] == 5 and state['mail_retryable'] == 0
                and state['mail_next_attempt_at'] is None, 'Attempt budget was not terminal')
        require('attempted=0' in cli('mail:work'), 'Exhausted mail was automatically retried')
        api('smoke-token', 503, False)
        require('pending=1' in cli('mail:retry-failed'), 'Explicit retry did not start a fresh budget')
        php("file_put_contents('.env', str_replace('MAIL_FROM=invalid', 'MAIL_FROM=no-reply@example.test', file_get_contents('.env')));")
        require('attempted=0' in cli('mail:work'), 'Automatic worker bypassed the new waiting period')
        require('sent=1' in cli('mail:retry-failed'), 'Explicit retry failed after sender repair')
        api('smoke-token', 200, True)
        php("require 'vendor/autoload.php'; (new \\formflow\\SqliteSubmissionRepository('storage/submissions.sqlite'))->create('smoke', ['message' => 'scheduled worker'], null, 'pending_mail');")
        run([
            "docker", "run", "-d", "--name", worker, "--read-only", "--tmpfs", "/tmp",
            "-v", volumes[0] + ":/var/www/html/storage",
            "-v", volumes[1] + ":/var/www/html/config",
            "-v", volumes[2] + ":/var/backups/formflow",
            "--entrypoint", "/bin/sh", image, "/var/www/html/bin/docker-worker",
        ])
        deadline = time.monotonic() + 30
        while time.monotonic() < deadline:
            result = subprocess.run(["docker", "exec", worker, "php", "-r", """
$state = @json_decode((string) @file_get_contents('storage/runtime/backup-status.json'), true);
$pdo = new PDO('sqlite:storage/submissions.sqlite');
exit(($state['status'] ?? '') === 'completed' && (int) $pdo->query("SELECT count(*) FROM submissions WHERE status = 'pending_mail'")->fetchColumn() === 0 && count(glob('/var/backups/formflow/*.tar')) === 1 ? 0 : 1);
"""], capture_output=True, timeout=5)
            if result.returncode == 0:
                break
            time.sleep(0.25)
        else:
            raise RuntimeError("Scheduled worker did not process mail and verify a backup: " + run(["docker", "logs", worker]))
        run(["docker", "rm", "-f", worker])
        # A tiny temporary backup filesystem forces a real ENOSPC. The failed
        # run must not erase the last success and must be retried on restart.
        php("$p='storage/runtime/backup-status.json'; $s=json_decode(file_get_contents($p), true); $s['last_success']='2000-01-01T00:00:00+00:00'; file_put_contents($p, json_encode($s)); file_put_contents('storage/uploads/full-disk.bin', str_repeat('x', 1048576));")
        run([
            "docker", "run", "--rm", "--read-only", "--tmpfs", "/tmp",
            "--tmpfs", "/var/backups/formflow:size=64k,uid=33,gid=33,mode=0700",
            "-v", volumes[0] + ":/var/www/html/storage",
            "-v", volumes[1] + ":/var/www/html/config",
            "--entrypoint", "php", image, "bin/formflow", "backup:scheduled", "--directory=/var/backups/formflow",
        ], expected=1)
        backup_state = json.loads(php("echo file_get_contents('storage/runtime/backup-status.json');"))
        require(backup_state['status'] == 'failed' and backup_state['last_success'] == '2000-01-01T00:00:00+00:00', 'Full backup disk did not report failure or preserve the last success')
        php("unlink('storage/uploads/full-disk.bin'); require 'vendor/autoload.php'; (new \\formflow\\SqliteSubmissionRepository('storage/submissions.sqlite'))->create('smoke', ['message' => 'restart worker'], null, 'pending_mail');")
        run([
            "docker", "run", "-d", "--name", worker, "--read-only", "--tmpfs", "/tmp",
            "-v", volumes[0] + ":/var/www/html/storage",
            "-v", volumes[1] + ":/var/www/html/config",
            "-v", volumes[2] + ":/var/backups/formflow",
            "--entrypoint", "/bin/sh", image, "/var/www/html/bin/docker-worker",
        ])
        deadline = time.monotonic() + 30
        while time.monotonic() < deadline:
            result = subprocess.run(["docker", "exec", worker, "php", "-r", """
$state = @json_decode((string) @file_get_contents('storage/runtime/backup-status.json'), true);
$pdo = new PDO('sqlite:storage/submissions.sqlite');
exit(($state['status'] ?? '') === 'completed' && (int) $pdo->query("SELECT count(*) FROM submissions WHERE status = 'pending_mail'")->fetchColumn() === 0 && count(glob('/var/backups/formflow/formflow-*.tar')) === 2 ? 0 : 1);
"""], capture_output=True, timeout=5)
            if result.returncode == 0:
                break
            time.sleep(0.25)
        else:
            raise RuntimeError("Worker did not recover after backup disk failure: " + run(["docker", "logs", worker]))
        run(["docker", "rm", "-f", worker])
        # A real HTTP request waits behind a backup lock, while health stays live.
        holder = subprocess.Popen([
            "docker", "exec", "-i", container, "php", "-r",
            "require 'vendor/autoload.php'; $lock=\\formflow\\OperationLock::acquire(getcwd(), true); echo \"locked\\n\"; fflush(STDOUT); fgets(STDIN);",
        ], stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
        request = None
        waiting_worker = None
        try:
            require(holder.stdout.readline().strip() == "locked", "Unable to acquire test backup lock")
            request = subprocess.Popen([
                "docker", "exec", container, "php", "-r", """
$c=curl_init('http://127.0.0.1/');
curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8]);
curl_exec($c);
exit(curl_getinfo($c, CURLINFO_RESPONSE_CODE) === 200 ? 0 : 1);
"""], stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
            waiting_worker = subprocess.Popen(["docker", "exec", container, "php", "bin/formflow", "mail:work"], stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
            time.sleep(0.5)
            require(request.poll() is None, "HTTP request did not wait for the backup lock")
            require(waiting_worker.poll() is None, "Mail worker did not wait for the backup lock")
            wait_ready()
            holder.stdin.write("release\n")
            holder.stdin.flush()
            holder.communicate(timeout=10)
            _, request_error = request.communicate(timeout=10)
            require(request.returncode == 0, "HTTP request did not resume after backup: " + request_error)
            _, worker_error = waiting_worker.communicate(timeout=10)
            require(waiting_worker.returncode == 0, "Mail worker did not resume after backup: " + worker_error)
        finally:
            if request is not None and request.poll() is None:
                request.kill()
                request.communicate()
            if waiting_worker is not None and waiting_worker.poll() is None:
                waiting_worker.kill()
                waiting_worker.communicate()
            if holder.poll() is None:
                holder.kill()
                holder.communicate()
        run(["docker", "restart", container])
        wait_ready()
        api("smoke-token", 200, True)
        print("Docker operations passed: read-only runtime, mail/heartbeat, API auth/status, full backup/restore, bounded mail retries, restart persistence.")
    finally:
        subprocess.run(["docker", "rm", "-f", worker], capture_output=True, timeout=30)
        subprocess.run(["docker", "rm", "-f", container], capture_output=True, timeout=30)
        for volume in volumes:
            subprocess.run(["docker", "volume", "rm", volume], capture_output=True, timeout=30)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--image", default="formflow-test", help="Already built production image")
    verify(parser.parse_args().image)

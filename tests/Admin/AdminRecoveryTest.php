<?php

declare(strict_types=1);

namespace formflow\Tests\Admin;

final class AdminRecoveryTest extends AdminTestCase
{
    public function testRecoveryTokenCanResetBootstrapPassword(): void
    {
        $files = $this->settingsFiles();
        $token = 'recovery-token';
        file_put_contents($files['env'], "RECOVERY_TOKEN_HASH='" . password_hash($token, PASSWORD_DEFAULT) . "'" . PHP_EOL, FILE_APPEND);

        try {
            $controller = $this->makeController(
                envPath: $files['env'],
                adminConfigPath: $files['admin'],
                securityConfigPath: $files['security']
            );

            $_GET = ['token' => $token];
            $redirect = $controller->handle('admin/recovery');
            $this->assertSame(302, $redirect['status']);
            $this->assertSame('/admin/recovery', $redirect['redirect']);

            $_GET = [];
            $get = $controller->handle('admin/recovery');
            $this->assertSame(200, $get['status']);
            $tokenCsrf = $this->csrfToken();

            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_POST = [
                'token' => $token,
                'password' => 'new-bootstrap-password',
                'csrf_token' => $tokenCsrf,
            ];
            $sessionBefore = session_id();

            $post = $controller->handle('admin/recovery');

            $this->assertSame(302, $post['status']);
            $this->assertNotSame($sessionBefore, session_id());
            $env = (string) file_get_contents($files['env']);
            $this->assertStringContainsString("RECOVERY_TOKEN_HASH=''", $env);
            preg_match("/ADMIN_PASSWORD_HASH='([^']+)'/", $env, $matches);
            $this->assertTrue(password_verify('new-bootstrap-password', $matches[1]));
        } finally {
            $_GET = [];
            $this->removeSettingsFiles($files);
        }
    }

    public function testRecoveryRejectsInvalidTokenAfterRedirectHop(): void
    {
        $files = $this->settingsFiles();
        file_put_contents($files['env'], "RECOVERY_TOKEN_HASH='" . password_hash('real-token', PASSWORD_DEFAULT) . "'" . PHP_EOL, FILE_APPEND);

        try {
            $controller = $this->makeController(
                envPath: $files['env'],
                adminConfigPath: $files['admin'],
                securityConfigPath: $files['security']
            );

            $_GET = ['token' => 'wrong-token'];
            $redirect = $controller->handle('admin/recovery');
            $this->assertSame(302, $redirect['status']);

            $_GET = [];
            $result = $controller->handle('admin/recovery');
            $this->assertSame(403, $result['status']);
        } finally {
            $_GET = [];
            $this->removeSettingsFiles($files);
        }
    }

    public function testRecoveryRejectsExpiredToken(): void
    {
        $files = $this->settingsFiles();
        file_put_contents($files['env'], implode(PHP_EOL, [
            "RECOVERY_TOKEN_HASH='" . password_hash('real-token', PASSWORD_DEFAULT) . "'",
            "RECOVERY_TOKEN_EXPIRES_AT='2000-01-01T00:00:00+00:00'",
            '',
        ]), FILE_APPEND);

        try {
            $controller = $this->makeController(
                envPath: $files['env'],
                adminConfigPath: $files['admin'],
                securityConfigPath: $files['security']
            );

            $_GET = ['token' => 'real-token'];
            $redirect = $controller->handle('admin/recovery');
            $this->assertSame(302, $redirect['status']);

            $_GET = [];
            $result = $controller->handle('admin/recovery');
            $this->assertSame(403, $result['status']);
        } finally {
            $_GET = [];
            $this->removeSettingsFiles($files);
        }
    }

    public function testRecoveryTokenCannotBeReusedAfterSuccessfulPasswordReset(): void
    {
        $files = $this->settingsFiles();
        file_put_contents($files['env'], "RECOVERY_TOKEN_HASH='" . password_hash('one-use-token', PASSWORD_DEFAULT) . "'\n", FILE_APPEND);
        try {
            $controller = $this->makeController(envPath: $files['env'], adminConfigPath: $files['admin'], securityConfigPath: $files['security']);
            $controller->handle('admin/login');
            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_POST = ['token' => 'one-use-token', 'password' => 'first-password', 'csrf_token' => $this->csrfToken()];
            self::assertSame(302, $controller->handle('admin/recovery')['status']);
            $afterReset = file_get_contents($files['env']);
            self::assertArrayNotHasKey('recovery_token', $_SESSION);
            $controller = $this->makeController(envPath: $files['env'], adminConfigPath: $files['admin'], securityConfigPath: $files['security']);
            $_POST['password'] = 'second-password';
            self::assertSame(403, $controller->handle('admin/recovery')['status']);
            self::assertSame($afterReset, file_get_contents($files['env']));
            preg_match("/ADMIN_PASSWORD_HASH='([^']+)'/", $afterReset, $matches);
            self::assertTrue(password_verify('first-password', $matches[1]));
            self::assertFalse(password_verify('second-password', $matches[1]));
        } finally {
            $this->removeSettingsFiles($files);
        }
    }

    public function testRecoveryCsrfFailurePreservesPasswordAndTokenForValidRetry(): void
    {
        $files = $this->settingsFiles();
        file_put_contents($files['env'], "RECOVERY_TOKEN_HASH='" . password_hash('recovery-token', PASSWORD_DEFAULT) . "'\n", FILE_APPEND);
        $before = file_get_contents($files['env']);
        try {
            $controller = $this->makeController(envPath: $files['env'], adminConfigPath: $files['admin'], securityConfigPath: $files['security']);
            $_GET = ['token' => 'recovery-token'];
            self::assertSame(302, $controller->handle('admin/recovery')['status']);
            $_GET = [];
            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_POST = ['password' => 'new-password', 'csrf_token' => 'forged'];
            self::assertSame(419, $controller->handle('admin/recovery')['status']);
            self::assertSame($before, file_get_contents($files['env']));
            self::assertSame('recovery-token', $_SESSION['recovery_token']);
            $_POST['csrf_token'] = $this->csrfToken();
            self::assertSame(302, $controller->handle('admin/recovery')['status']);
            preg_match("/ADMIN_PASSWORD_HASH='([^']+)'/", file_get_contents($files['env']), $matches);
            self::assertTrue(password_verify('new-password', $matches[1]));
            self::assertStringContainsString("RECOVERY_TOKEN_HASH=''", file_get_contents($files['env']));
        } finally {
            $_GET = [];
            $this->removeSettingsFiles($files);
        }
    }
}

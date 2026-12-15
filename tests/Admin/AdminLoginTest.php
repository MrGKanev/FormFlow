<?php

declare(strict_types=1);

namespace formflow\Tests\Admin;

use formflow\SqliteAdminUserRepository;

final class AdminLoginTest extends AdminTestCase
{
    public function testNonWhitelistedIpReturns403(): void
    {
        $controller = $this->makeController(['198.51.100.1']);

        $result = $controller->handle('admin');

        $this->assertSame(403, $result['status']);
    }

    public function testNonWhitelistedIpReturns403EvenForLoginRoute(): void
    {
        $controller = $this->makeController(['198.51.100.1']);

        $result = $controller->handle('admin/login');

        $this->assertSame(403, $result['status']);
    }

    public function testDashboardRedirectsToLoginWhenNotAuthenticated(): void
    {
        $controller = $this->makeController();

        $result = $controller->handle('admin');

        $this->assertSame(302, $result['status']);
        $this->assertSame('/admin/login', $result['redirect']);
    }

    public function testLoginGetRendersForm(): void
    {
        $controller = $this->makeController();

        $result = $controller->handle('admin/login');

        $this->assertSame(200, $result['status']);
        $this->assertStringContainsString('<form', $result['body']);
    }

    public function testLoginPostWithWrongPasswordReturns401(): void
    {
        $controller = $this->makeController();

        $controller->handle('admin/login');
        $token = $this->csrfToken();

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['username' => 'admin', 'password' => 'wrong', 'csrf_token' => $token];

        $result = $controller->handle('admin/login');

        $this->assertSame(401, $result['status']);
    }

    public function testLoginPostWithWrongCsrfTokenReturns419(): void
    {
        $controller = $this->makeController();

        $controller->handle('admin/login');

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['username' => 'admin', 'password' => self::PASSWORD, 'csrf_token' => 'wrong-token'];

        $result = $controller->handle('admin/login');

        $this->assertSame(419, $result['status']);
    }

    public function testLoginPostWithCorrectCredentialsRedirectsToDashboard(): void
    {
        $controller = $this->makeController();

        $controller->handle('admin/login');
        $token = $this->csrfToken();

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['username' => 'admin', 'password' => self::PASSWORD, 'csrf_token' => $token];

        $result = $controller->handle('admin/login');

        $this->assertSame(302, $result['status']);
        $this->assertSame('/admin', $result['redirect']);
    }

    public function testLoginPageShowsDevBypassButtonOnlyWhenLocalAndEnabled(): void
    {
        $controller = $this->makeController(['203.0.113.10']);
        $result = $controller->handle('admin/login');
        $this->assertStringNotContainsString('dev_bypass', $result['body']);

        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $localController = $this->makeController(['127.0.0.1'], devLoginEnabled: true);
        $localResult = $localController->handle('admin/login');
        $this->assertStringContainsString('dev_bypass', $localResult['body']);
    }

    public function testDevBypassButtonHiddenWhenLoopbackButNotEnabled(): void
    {
        // Simulates a reverse proxy talking to PHP-FPM over 127.0.0.1: the
        // request looks loopback, but devLoginEnabled defaults to false in
        // production, so the button must not appear.
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $controller = $this->makeController(['127.0.0.1'], devLoginEnabled: false);

        $result = $controller->handle('admin/login');

        $this->assertStringNotContainsString('dev_bypass', $result['body']);
    }

    public function testDevBypassLoginSucceedsFromLoopbackWhenEnabled(): void
    {
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $controller = $this->makeController(['127.0.0.1'], devLoginEnabled: true);

        $controller->handle('admin/login');
        $token = $this->csrfToken();

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['dev_bypass' => '1', 'csrf_token' => $token];

        $result = $controller->handle('admin/login');

        $this->assertSame(302, $result['status']);
        $this->assertSame('/admin', $result['redirect']);
    }

    public function testDevBypassLoginFailsWhenNotLoopbackEvenIfEnabled(): void
    {
        // Whitelisted but not a loopback address: the outer IP-whitelist gate
        // passes, isolating the loopback-only check inside handleLogin().
        $controller = $this->makeController(['203.0.113.10'], devLoginEnabled: true);

        $controller->handle('admin/login');
        $token = $this->csrfToken();

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['dev_bypass' => '1', 'csrf_token' => $token];

        $result = $controller->handle('admin/login');

        $this->assertSame(401, $result['status']);
    }

    public function testDevBypassLoginFailsFromLoopbackWhenNotEnabled(): void
    {
        // The critical regression case: REMOTE_ADDR looks loopback (e.g. Nginx
        // proxying to PHP-FPM over 127.0.0.1 without real_ip configured), but
        // devLoginEnabled is false (the production default) - must not bypass.
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $controller = $this->makeController(['127.0.0.1'], devLoginEnabled: false);

        $controller->handle('admin/login');
        $token = $this->csrfToken();

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['dev_bypass' => '1', 'csrf_token' => $token];

        $result = $controller->handle('admin/login');

        $this->assertSame(401, $result['status']);
    }

    public function testDeletedAdminSessionRedirectsToLoginOnNextProtectedRequest(): void
    {
        $users = new SqliteAdminUserRepository(':memory:');
        $users->create('admin', password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]));
        $controller = $this->makeController(adminUsers: $users);
        $this->login($controller);
        $this->assertSame(200, $controller->handle('admin')['status']);
        $users->delete($users->findByUsername('admin')['id']);

        $response = $controller->handle('admin');
        $this->assertSame(302, $response['status']);
        $this->assertSame('/admin/login', $response['redirect']);
        $this->assertArrayNotHasKey('admin_identity', $_SESSION);
    }

    public function testDevelopmentSessionRequiresLocalContextOnEveryProtectedRequest(): void
    {
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $controller = $this->makeController(['127.0.0.1', '203.0.113.10'], devLoginEnabled: true);
        $controller->handle('admin/login');
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['dev_bypass' => '1', 'csrf_token' => $this->csrfToken()];
        $this->assertSame(302, $controller->handle('admin/login')['status']);
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_POST = [];
        $this->assertSame(200, $controller->handle('admin')['status']);
        $_SERVER['REMOTE_ADDR'] = '203.0.113.10';
        $this->assertSame('/admin/login', $controller->handle('admin')['redirect']);
    }

    public function testDisablingDevelopmentBypassRevokesExistingDevelopmentSession(): void
    {
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $controller = $this->makeController(['127.0.0.1'], devLoginEnabled: true);
        $controller->handle('admin/login');
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['dev_bypass' => '1', 'csrf_token' => $this->csrfToken()];
        $controller->handle('admin/login');
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_POST = [];
        $disabled = $this->makeController(['127.0.0.1'], devLoginEnabled: false);
        $this->assertSame('/admin/login', $disabled->handle('admin')['redirect']);
    }

    public function testLoginLockoutReturns429AfterTooManyAttempts(): void
    {
        $controller = $this->makeController();

        $controller->handle('admin/login');
        $token = $this->csrfToken();

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['username' => 'admin', 'password' => 'wrong', 'csrf_token' => $token];

        for ($i = 0; $i < 5; $i++) {
            $controller->handle('admin/login');
        }

        $result = $controller->handle('admin/login');

        $this->assertSame(429, $result['status']);
    }

    public function testLogoutClearsSessionAndRedirectsToLogin(): void
    {
        $controller = $this->makeController();
        $this->login($controller);

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $result = $controller->handle('admin/logout');

        $this->assertSame(302, $result['status']);
        $this->assertSame('/admin/login', $result['redirect']);
        $this->assertSame(200, $controller->handle('admin')['status']);

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['csrf_token' => 'wrong-token'];
        $this->assertSame(419, $controller->handle('admin/logout')['status']);
        $this->assertSame(200, $controller->handle('admin')['status']);

        $_POST = ['csrf_token' => $this->csrfToken()];
        $result = $controller->handle('admin/logout');

        $this->assertSame(302, $result['status']);
        $this->assertSame('/admin/login', $result['redirect']);

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_POST = [];
        $dashboard = $controller->handle('admin');
        $this->assertSame(302, $dashboard['status']);
        $this->assertSame('/admin/login', $dashboard['redirect']);
    }

    public function testDbAdminUserCanLogin(): void
    {
        $users = new SqliteAdminUserRepository(':memory:');
        $users->create('teammate', password_hash('team-password', PASSWORD_DEFAULT));
        $controller = $this->makeController(adminUsers: $users);

        $controller->handle('admin/login');
        $token = $this->csrfToken();

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['username' => 'teammate', 'password' => 'team-password', 'csrf_token' => $token];

        $result = $controller->handle('admin/login');

        $this->assertSame(302, $result['status']);
        $this->assertSame('/admin', $result['redirect']);
    }
}

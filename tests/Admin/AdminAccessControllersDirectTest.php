<?php

declare(strict_types=1);

namespace formflow\Tests\Admin;

use formflow\Admin\AdminAuditController;
use formflow\Admin\AdminUserController;
use formflow\Admin\AdminWhitelistController;
use formflow\SqliteAdminUserRepository;
use formflow\SqliteAdminWhitelistRepository;
use PHPUnit\Framework\Attributes\DataProvider;

/** Drives the users, whitelist and audit controllers directly, without the router or login flow. */
final class AdminAccessControllersDirectTest extends AdminDirectControllerTestCase
{
    private function users(?SqliteAdminUserRepository $repo = null): AdminUserController
    {
        return new AdminUserController($repo, $this->settingsService(), $this->audit, $this->auth(), $this->renderer());
    }

    private function whitelist(SqliteAdminWhitelistRepository $repo): AdminWhitelistController
    {
        return new AdminWhitelistController($repo, ['203.0.113.10'], $this->renderer());
    }

    public function testUsersReturns503WhenRepositoryIsMissing(): void
    {
        $this->assertSame(503, $this->users(null)->handle()['status']);
    }

    public function testUsersListRendersExistingUsers(): void
    {
        $repo = new SqliteAdminUserRepository(':memory:');
        $repo->create('second-admin', password_hash('long-enough', PASSWORD_DEFAULT));

        $result = $this->users($repo)->handle();

        $this->assertSame(200, $result['status']);
        $this->assertStringContainsString('second-admin', (string) $result['body']);
    }

    public function testUsersPostWithWrongCsrfTokenIsRejectedAndChangesNothing(): void
    {
        $repo = new SqliteAdminUserRepository(':memory:');
        $this->post(['action' => 'create', 'username' => 'intruder', 'password' => 'long-enough', 'csrf_token' => 'wrong']);

        $this->assertSame(419, $this->users($repo)->handle()['status']);
        $this->assertSame([], $repo->list());
        $this->assertSame([], $this->auditEntries());
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function invalidUsers(): iterable
    {
        yield 'too short name' => ['ab', 'long-enough', 'Username must be'];
        yield 'too long name' => [str_repeat('a', 81), 'long-enough', 'Username must be'];
        yield 'space in name' => ['bad name', 'long-enough', 'Username must be'];
        yield 'html in name' => ['<script>', 'long-enough', 'Username must be'];
        yield 'newline in name' => ["valid\nname", 'long-enough', 'Username must be'];
        yield 'short password' => ['valid-name', '1234567', 'at least 8'];
        yield 'empty password' => ['valid-name', '', 'at least 8'];
    }

    #[DataProvider('invalidUsers')]
    public function testUsersCreateRejectsInvalidInputWith422(string $username, string $password, string $message): void
    {
        $repo = new SqliteAdminUserRepository(':memory:');
        $this->post(['action' => 'create', 'username' => $username, 'password' => $password]);

        $result = $this->users($repo)->handle();

        $this->assertSame(422, $result['status']);
        $this->assertStringContainsString($message, (string) $result['body']);
        $this->assertSame([], $repo->list());
        $this->assertSame([], $this->auditEntries());
    }

    public function testUsersCreateAcceptsBoundaryUsernamesAndStoresHashedPassword(): void
    {
        $repo = new SqliteAdminUserRepository(':memory:');

        foreach ([str_repeat('a', 3), str_repeat('b', 80), 'first.last@example-corp_1'] as $name) {
            $this->post(['action' => 'create', 'username' => $name, 'password' => '12345678']);
            $this->assertSame(302, $this->users($repo)->handle()['status'], $name);
        }

        $stored = $repo->findByUsername('aaa');
        $this->assertNotNull($stored);
        $this->assertNotSame('12345678', $stored['password_hash']);
        $this->assertTrue(password_verify('12345678', $stored['password_hash']));
        $this->assertCount(3, $repo->list());
    }

    public function testUsersCreateStoresOptionalTotpSecretOnlyWhenGiven(): void
    {
        $repo = new SqliteAdminUserRepository(':memory:');
        $this->post(['action' => 'create', 'username' => 'with-totp', 'password' => '12345678', 'totp_secret' => ' JBSWY3DPEHPK3PXP ']);
        $this->users($repo)->handle();
        $this->post(['action' => 'create', 'username' => 'no-totp', 'password' => '12345678', 'totp_secret' => '   ']);
        $this->users($repo)->handle();

        $this->assertSame('JBSWY3DPEHPK3PXP', $repo->findByUsername('with-totp')['totp_secret'] ?? null);
        $row = $repo->findByUsername('no-totp');
        $this->assertNotNull($row);
        $this->assertNull($row['totp_secret']);
    }

    public function testUsersCreateDuplicateReturns422WithoutSecondAuditEntry(): void
    {
        $repo = new SqliteAdminUserRepository(':memory:');
        $this->post(['action' => 'create', 'username' => 'dupe', 'password' => '12345678']);
        $this->users($repo)->handle();

        $this->post(['action' => 'create', 'username' => 'dupe', 'password' => '87654321']);
        $result = $this->users($repo)->handle();

        $this->assertSame(422, $result['status']);
        $this->assertStringContainsString('already exists', (string) $result['body']);
        $this->assertCount(1, $this->auditEntries());
    }

    public function testUsersDeleteRemovesOnlyTheTargetAndAudits(): void
    {
        $repo = new SqliteAdminUserRepository(':memory:');
        $repo->create('keep', password_hash('12345678', PASSWORD_DEFAULT));
        $repo->create('drop', password_hash('12345678', PASSWORD_DEFAULT));
        $id = (int) $repo->findByUsername('drop')['id'];

        $this->post(['action' => 'delete', 'id' => (string) $id]);
        $result = $this->users($repo)->handle();

        $this->assertSame(302, $result['status']);
        $this->assertNull($repo->findByUsername('drop'));
        $this->assertNotNull($repo->findByUsername('keep'));
        $this->assertSame('admin_user.delete', $this->auditEntries()[0]['action']);
        $this->assertSame('admin', $this->auditEntries()[0]['username']);
    }

    public function testUsersDeleteOfUnknownIdAndUnknownActionAreHarmless(): void
    {
        $repo = new SqliteAdminUserRepository(':memory:');
        $repo->create('stay', password_hash('12345678', PASSWORD_DEFAULT));

        $this->post(['action' => 'delete', 'id' => 'not-a-number']);
        $this->assertSame(302, $this->users($repo)->handle()['status']);
        $this->post(['action' => 'explode']);
        $this->assertSame(302, $this->users($repo)->handle()['status']);

        $this->assertCount(1, $repo->list());
    }

    public function testUsersPageEscapesUsernamesInOutput(): void
    {
        $repo = new SqliteAdminUserRepository(':memory:');
        $repo->create('<img src=x onerror=alert(1)>', password_hash('12345678', PASSWORD_DEFAULT));

        $body = (string) $this->users($repo)->handle()['body'];

        $this->assertStringNotContainsString('<img src=x', $body);
    }

    public function testWhitelistRejectsMissingOrWrongCsrfToken(): void
    {
        $repo = new SqliteAdminWhitelistRepository(':memory:');

        $this->post(['action' => 'add', 'ip_or_cidr' => '198.51.100.1'], false);
        $this->assertSame(419, $this->whitelist($repo)->handle()['status']);
        $this->post(['action' => 'add', 'ip_or_cidr' => '198.51.100.1', 'csrf_token' => 'nope']);
        $this->assertSame(419, $this->whitelist($repo)->handle()['status']);

        $this->assertSame([], $repo->list());
    }

    public function testWhitelistAddTrimsInputAndStoresEmptyNoteAsNull(): void
    {
        $repo = new SqliteAdminWhitelistRepository(':memory:');
        $this->post(['action' => 'add', 'ip_or_cidr' => '  198.51.100.0/24 ', 'note' => '   ']);

        $this->assertSame(302, $this->whitelist($repo)->handle()['status']);

        $entry = $repo->list()[0];
        $this->assertSame('198.51.100.0/24', $entry['ip_or_cidr']);
        $this->assertNull($entry['note']);
    }

    public function testWhitelistDuplicateReturns422AndKeepsSingleEntry(): void
    {
        $repo = new SqliteAdminWhitelistRepository(':memory:');
        $this->post(['action' => 'add', 'ip_or_cidr' => '198.51.100.1']);
        $this->whitelist($repo)->handle();

        $result = $this->whitelist($repo)->handle();

        $this->assertSame(422, $result['status']);
        $this->assertStringContainsString('already whitelisted', (string) $result['body']);
        $this->assertCount(1, $repo->list());
    }

    public function testWhitelistRemoveOfUnknownIdLeavesOtherEntries(): void
    {
        $repo = new SqliteAdminWhitelistRepository(':memory:');
        $repo->add('198.51.100.1', null);

        $this->post(['action' => 'remove', 'id' => '9999']);
        $this->assertSame(302, $this->whitelist($repo)->handle()['status']);

        $this->assertCount(1, $repo->list());
    }

    public function testWhitelistGetListsConfiguredAndStoredEntriesEscaped(): void
    {
        $repo = new SqliteAdminWhitelistRepository(':memory:');
        $repo->add('198.51.100.1', '<b>office</b>');

        $body = (string) $this->whitelist($repo)->handle()['body'];

        $this->assertStringContainsString('203.0.113.10', $body);
        $this->assertStringContainsString('198.51.100.1', $body);
        $this->assertStringNotContainsString('<b>office</b>', $body);
    }

    public function testAuditPaginatesFiftyPerPageAndClampsPage(): void
    {
        for ($i = 1; $i <= 120; $i++) {
            $this->audit->record('admin', 'test.action', 'entry-' . sprintf('%03d', $i));
        }
        $controller = new AdminAuditController($this->audit, $this->renderer());

        $_GET = ['page' => '3'];
        $third = (string) $controller->handle()['body'];
        $this->assertStringContainsString('entry-001', $third);
        $this->assertStringNotContainsString('entry-100', $third);

        $_GET = ['page' => '-5'];
        $first = (string) $controller->handle()['body'];
        $this->assertStringContainsString('entry-120', $first);
        $this->assertStringNotContainsString('entry-001', $first);

        $_GET = ['page' => 'abc'];
        $this->assertSame(200, $controller->handle()['status']);
    }

    public function testAuditWithoutRepositoryRendersEmptyPage(): void
    {
        $result = (new AdminAuditController(null, $this->renderer()))->handle();

        $this->assertSame(200, $result['status']);
    }
}

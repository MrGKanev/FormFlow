<?php

declare(strict_types=1);

namespace formflow\Tests\Admin;

use formflow\Admin\AdminFormController;
use formflow\FormApiKeyRepositoryInterface;
use formflow\FormConfigRepositoryInterface;
use formflow\SqliteFormApiKeyRepository;
use formflow\SqliteFormRepository;

final class AdminFormControllerTest extends AdminDirectControllerTestCase
{
    private SqliteFormRepository $forms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->forms = new SqliteFormRepository(':memory:');
    }

    private function controller(?FormConfigRepositoryInterface $repository = null, ?FormApiKeyRepositoryInterface $apiKeys = null): AdminFormController
    {
        $repository ??= $this->forms;

        return new AdminFormController(
            $repository->all(),
            $apiKeys ?? new SqliteFormApiKeyRepository(':memory:'),
            $repository,
            $this->settingsService(),
            $this->audit,
            $this->auth(),
            $this->renderer()
        );
    }

    /** @return array<string, string> */
    private function validForm(array $overrides = []): array
    {
        return $overrides + [
            'form_id' => 'newsletter',
            'recipient' => 'news@example.com',
            'allowed_origins' => 'https://example.com',
            'subject' => 'Typed subject',
            'rate_limit_max' => '3',
            'rate_limit_window' => '15',
            'daily_limit' => '50',
            'upload_max_file_size_mb' => '6',
            'upload_max_files' => '2',
            'upload_allowed_extensions' => 'pdf',
        ];
    }

    public function testCreateRejectsMissingAndWrongCsrfWithoutWritingOrAuditing(): void
    {
        foreach ([false, true] as $wrongToken) {
            $this->post($this->validForm($wrongToken ? ['csrf_token' => 'wrong'] : []), withToken: false);

            $response = $this->controller()->create();

            self::assertSame(419, $response['status']);
        }
        self::assertSame([], $this->forms->all());
        self::assertSame([], $this->auditEntries());
    }

    public function testCreatePersistsFormAndAuditsWhoDidIt(): void
    {
        $this->post($this->validForm());

        $response = $this->controller()->create();

        self::assertSame(302, $response['status']);
        self::assertSame('/admin/forms', $response['redirect']);
        self::assertSame('news@example.com', $this->forms->all()['newsletter']['recipient']);
        self::assertSame([['action' => 'form.create', 'detail' => 'Created form "newsletter" with an API key.', 'username' => 'admin']], $this->auditEntries());
    }

    public function testCreateWithInvalidDataReturns422KeepsTypedValuesAndStoresNothing(): void
    {
        $this->post($this->validForm(['recipient' => 'not-an-email', 'subject' => 'Keep this subject']));

        $response = $this->controller()->create();

        self::assertSame(422, $response['status']);
        self::assertStringContainsString('Keep this subject', $response['body']);
        self::assertStringContainsString('value="newsletter"', $response['body']);
        self::assertSame([], $this->forms->all());
        self::assertSame([], $this->auditEntries());
    }

    public function testCreateDuplicateIdReturns422AndKeepsOriginal(): void
    {
        $this->forms->create('newsletter', ['recipient' => 'original@example.com']);
        $this->post($this->validForm());

        $response = $this->controller()->create();

        self::assertSame(422, $response['status']);
        self::assertStringContainsString('already exists', $response['body']);
        self::assertSame('original@example.com', $this->forms->all()['newsletter']['recipient']);
        self::assertSame([], $this->auditEntries());
    }

    public function testCreateRollsBackTheFormWhenApiKeyGenerationFails(): void
    {
        $apiKeys = $this->createStub(FormApiKeyRepositoryInterface::class);
        $apiKeys->method('regenerate')->willThrowException(new \RuntimeException('key store down'));
        $this->post($this->validForm());

        try {
            $this->controller(apiKeys: $apiKeys)->create();
            self::fail('The write failure must propagate.');
        } catch (\RuntimeException $exception) {
            self::assertSame('key store down', $exception->getMessage());
        }

        self::assertSame([], $this->forms->all());
        self::assertSame([], $this->auditEntries());
    }

    public function testEditOfUnknownFormReturns404ForGetAndPostWithoutTouchingStorage(): void
    {
        $controller = $this->controller();

        self::assertSame(404, $controller->edit('missing')['status']);

        $this->post($this->validForm());
        self::assertSame(404, $controller->edit('missing')['status']);
        self::assertSame(404, $controller->edit(rawurlencode('mis sing'))['status']);
        self::assertSame([], $this->forms->all());
        self::assertSame([], $this->auditEntries());
    }

    public function testEditRejectsBadCsrfAndLeavesFormUntouched(): void
    {
        $this->forms->create('newsletter', ['recipient' => 'old@example.com']);
        $this->post($this->validForm(['recipient' => 'new@example.com']), withToken: false);

        $response = $this->controller()->edit('newsletter');

        self::assertSame(419, $response['status']);
        self::assertSame('old@example.com', $this->forms->all()['newsletter']['recipient']);
        self::assertSame([], $this->auditEntries());
    }

    public function testEditWithInvalidDataReturns422PreservesTypedValuesAndKeepsStoredConfig(): void
    {
        $this->forms->create('newsletter', ['recipient' => 'old@example.com', 'subject' => 'Old subject']);
        $this->post($this->validForm(['recipient' => 'broken', 'subject' => 'Half typed subject']));

        $response = $this->controller()->edit('newsletter');

        self::assertSame(422, $response['status']);
        self::assertStringContainsString('Half typed subject', $response['body']);
        self::assertSame('old@example.com', $this->forms->all()['newsletter']['recipient']);
        self::assertSame('Old subject', $this->forms->all()['newsletter']['subject']);
        self::assertSame([], $this->auditEntries());
    }

    public function testEditSuccessUpdatesAndAudits(): void
    {
        $this->forms->create('newsletter', ['recipient' => 'old@example.com']);
        $this->post($this->validForm(['recipient' => 'new@example.com']));

        $response = $this->controller()->edit('newsletter');

        self::assertSame(302, $response['status']);
        self::assertSame('new@example.com', $this->forms->all()['newsletter']['recipient']);
        self::assertSame(['form.update'], array_column($this->auditEntries(), 'action'));
    }

    public function testEditWriteFailurePropagatesWithoutAuditAndKeepsStoredConfig(): void
    {
        $this->forms->create('newsletter', ['recipient' => 'old@example.com']);
        $stored = $this->forms;
        $repository = $this->createStub(FormConfigRepositoryInterface::class);
        $repository->method('all')->willReturnCallback($stored->all(...));
        $repository->method('update')->willThrowException(new \RuntimeException('disk full'));
        $this->post($this->validForm(['recipient' => 'new@example.com']));

        try {
            $this->controller($repository)->edit('newsletter');
            self::fail('The write failure must propagate.');
        } catch (\RuntimeException $exception) {
            self::assertSame('disk full', $exception->getMessage());
        }

        self::assertSame('old@example.com', $this->forms->all()['newsletter']['recipient']);
        self::assertSame([], $this->auditEntries());
    }

    public function testDeleteRequiresPostAndCsrfThenRemovesAndAudits(): void
    {
        $this->forms->create('newsletter', ['recipient' => 'news@example.com']);
        $controller = $this->controller();

        self::assertSame(405, $controller->delete('newsletter')['status']);

        $this->post([], withToken: false);
        self::assertSame(419, $controller->delete('newsletter')['status']);
        self::assertArrayHasKey('newsletter', $this->forms->all());
        self::assertSame([], $this->auditEntries());

        $this->post();
        $response = $controller->delete('newsletter');
        self::assertSame(302, $response['status']);
        self::assertSame([], $this->forms->all());
        self::assertSame([['action' => 'form.delete', 'detail' => 'Deleted dynamic form "newsletter".', 'username' => 'admin']], $this->auditEntries());
    }

    public function testDeleteOfUnknownFormReturns404WithoutAuditEntry(): void
    {
        $this->post();

        $response = $this->controller()->delete('missing');

        self::assertSame(404, $response['status']);
        self::assertSame([], $this->auditEntries());
    }
}

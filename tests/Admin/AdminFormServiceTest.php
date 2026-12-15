<?php

declare(strict_types=1);

namespace formflow\Tests\Admin;

use formflow\Admin\AdminFormService;
use formflow\FormApiKeyRepositoryInterface;
use formflow\FormConfigRepositoryInterface;
use formflow\SqliteFormRepository;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class AdminFormServiceTest extends TestCase
{
    private function input(): array
    {
        return ['form_id' => 'contact', 'recipient' => 'owner@example.com', 'allowed_origins' => 'https://example.com'];
    }

    public function testTranslationsSurviveCreateEditRoundTrip(): void
    {
        $forms = new SqliteFormRepository(':memory:');
        $service = new AdminFormService([], $forms, $this->createStub(FormApiKeyRepositoryInterface::class));
        $service->create($this->input() + ['default_language' => 'en', 'translations_json' => '{"de":{"auto_reply_body":"Hallo {{name}}"}}']);

        $values = $service->valuesFromConfig('contact', $forms->all()['contact']);
        self::assertSame('en', $values['default_language']);
        self::assertStringContainsString('"auto_reply_body": "Hallo {{name}}"', $values['translations_json']);

        // Empty strings stand for unchecked boxes in the edit form, which a browser would not submit.
        $service->update('contact', array_filter($values, static fn (mixed $value): bool => $value !== '') + $this->input());
        self::assertSame(['de' => ['auto_reply_body' => 'Hallo {{name}}']], $forms->all()['contact']['translations']);
    }

    public function testKeyFailureRemovesNewFormAndPreservesExistingForms(): void
    {
        $forms = new SqliteFormRepository(':memory:');
        $forms->create('existing', ['recipient' => 'keep@example.com']);
        $before = $forms->all();
        $keys = $this->createMock(FormApiKeyRepositoryInterface::class);
        $keys->expects($this->once())->method('regenerate')->with('contact')->willReturnCallback(static function () use ($forms): never {
            self::assertTrue($forms->exists('contact'));
            throw new RuntimeException('Key storage unavailable');
        });
        try {
            (new AdminFormService([], $forms, $keys))->create($this->input());
            self::fail('Key persistence failure must be surfaced.');
        } catch (RuntimeException $exception) {
            self::assertSame('Key storage unavailable', $exception->getMessage());
        }
        self::assertSame($before, $forms->all());
    }

    public function testFormWriteFailureDoesNotGenerateKeyOrDeleteAnExistingForm(): void
    {
        $forms = $this->createMock(FormConfigRepositoryInterface::class);
        $forms->method('exists')->willReturn(false);
        $forms->expects($this->once())->method('create')->willThrowException(new RuntimeException('Write unavailable'));
        $forms->expects($this->never())->method('delete');
        $keys = $this->createMock(FormApiKeyRepositoryInterface::class);
        $keys->expects($this->never())->method('regenerate');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Write unavailable');
        (new AdminFormService([], $forms, $keys))->create($this->input());
    }
}

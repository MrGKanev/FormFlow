<?php

declare(strict_types=1);

namespace formflow\Tests;

use formflow\FormConfigValidator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FormConfigValidatorEdgeCasesTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function base(array $override = []): array
    {
        return $override + ['recipient' => 'hello@example.com', 'allowed_origins' => ['https://example.com']];
    }

    /** @return iterable<string, array{string}> */
    public static function validFormIds(): iterable
    {
        yield 'two chars' => ['ab'];
        yield 'sixty four chars' => [str_repeat('a', 64)];
        yield 'digits first' => ['1form'];
        yield 'dash and underscore' => ['my-form_2'];
    }

    #[DataProvider('validFormIds')]
    public function testValidFormIds(string $id): void
    {
        $this->assertSame($id, FormConfigValidator::normalize($id, self::base())['name']);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidFormIds(): iterable
    {
        yield 'empty' => [''];
        yield 'single char' => ['a'];
        yield 'too long' => [str_repeat('a', 65)];
        yield 'uppercase' => ['Contact'];
        yield 'leading dash' => ['-form'];
        yield 'leading underscore' => ['_form'];
        yield 'space' => ['my form'];
        yield 'slash' => ['a/b'];
        yield 'traversal' => ['../x'];
        yield 'trailing newline' => ["contact\n"];
        yield 'unicode' => ['формуляр'];
    }

    #[DataProvider('invalidFormIds')]
    public function testInvalidFormIdsAreRejected(string $id): void
    {
        $this->expectException(InvalidArgumentException::class);
        FormConfigValidator::normalize($id, self::base());
    }

    /** @return iterable<string, array{string}> */
    public static function invalidRecipients(): iterable
    {
        yield 'empty' => [''];
        yield 'no at' => ['hello.example.com'];
        yield 'two at' => ['a@b@example.com'];
        yield 'header injection' => ["a@example.com\r\nBcc: x@example.com"];
        yield 'list' => ['a@example.com, b@example.com'];
        yield 'display name' => ['Bob <bob@example.com>'];
    }

    #[DataProvider('invalidRecipients')]
    public function testInvalidRecipientsAreRejected(string $recipient): void
    {
        $this->expectException(InvalidArgumentException::class);
        FormConfigValidator::normalize('contact', ['recipient' => $recipient]);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidUrls(): iterable
    {
        yield 'javascript origin' => [['allowed_origins' => ['javascript:alert(1)']]];
        yield 'ftp origin' => [['allowed_origins' => ['ftp://example.com']]];
        yield 'bare host origin' => [['allowed_origins' => ['example.com']]];
        yield 'one bad origin among good' => [['allowed_origins' => ['https://ok.example.com', 'nope']]];
        yield 'data redirect' => [['success_redirect' => 'data:text/html,hi']];
        yield 'relative redirect' => [['success_redirect' => '/thanks']];
    }

    /** @param array<string, mixed> $override */
    #[DataProvider('invalidUrls')]
    public function testInvalidUrlsAreRejected(array $override): void
    {
        $this->expectException(InvalidArgumentException::class);
        FormConfigValidator::normalize('contact', self::base($override));
    }

    public function testRequireAllowedOriginsOnlyEnforcedWhenAsked(): void
    {
        $this->assertSame([], FormConfigValidator::normalize('contact', ['recipient' => 'a@example.com'])['allowed_origins']);

        $this->expectException(InvalidArgumentException::class);
        FormConfigValidator::normalize('contact', ['recipient' => 'a@example.com'], true);
    }

    public function testLimitsAreClampedToAtLeastOne(): void
    {
        $config = FormConfigValidator::normalize('contact', self::base([
            'rate_limit_per_ip' => ['max' => -5, 'window_minutes' => 0],
            'daily_limit' => 0,
        ]));

        $this->assertSame(['max' => 1, 'window_minutes' => 1], $config['rate_limit_per_ip']);
        $this->assertSame(1, $config['daily_limit']);
    }

    public function testNonNumericLimitsFallBackToClampedValues(): void
    {
        $config = FormConfigValidator::normalize('contact', self::base(['daily_limit' => 'lots', 'rate_limit_per_ip' => 'many']));

        $this->assertSame(1, $config['daily_limit']);
        $this->assertSame(['max' => 5, 'window_minutes' => 10], $config['rate_limit_per_ip']);
    }

    public function testMinFillSecondsIsCappedAndNonPositiveIsDropped(): void
    {
        $this->assertSame(600, FormConfigValidator::normalize('contact', self::base(['min_fill_seconds' => 99999]))['min_fill_seconds']);
        $this->assertArrayNotHasKey('min_fill_seconds', FormConfigValidator::normalize('contact', self::base(['min_fill_seconds' => -3])));
        $this->assertArrayNotHasKey('min_fill_seconds', FormConfigValidator::normalize('contact', self::base(['min_fill_seconds' => 'x'])));
    }

    public function testHoneypotCannotUseReservedOrMalformedNames(): void
    {
        foreach (array_merge(FormConfigValidator::RESERVED_FIELDS, ['1bad', 'has space', str_repeat('a', 65)]) as $name) {
            try {
                FormConfigValidator::normalize('contact', self::base(['honeypot_field' => $name]));
                $this->fail('Expected rejection for ' . json_encode($name));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testUnknownCaptchaProviderIsRejectedAndLegacyTurnstileFlagStillWorks(): void
    {
        $this->assertSame('turnstile', FormConfigValidator::normalize('contact', self::base(['turnstile' => true]))['captcha_provider']);
        $this->assertSame('none', FormConfigValidator::normalize('contact', self::base())['captcha_provider']);

        $this->expectException(InvalidArgumentException::class);
        FormConfigValidator::normalize('contact', self::base(['captcha_provider' => 'made-up']));
    }

    public function testTranslationLimits(): void
    {
        $many = [];
        foreach (range(1, 11) as $i) {
            $many['x' . $i] = ['subject' => 'Hi'];
        }
        foreach ([
            ['translations' => $many],
            ['translations' => 'not-an-array'],
            ['translations' => ['en' => 'text']],
            ['translations' => ['not a code!' => ['subject' => 'x']]],
            ['translations' => ['en' => ['subject' => str_repeat('a', 181)]]],
            ['translations' => ['en' => ['subject' => "two\nlines"]]],
            ['translations' => ['en' => ['subject' => ['array']]]],
            ['default_language' => 'not a language'],
        ] as $override) {
            try {
                FormConfigValidator::normalize('contact', self::base($override));
                $this->fail('Expected rejection for ' . json_encode($override));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testRulesMustBeText(): void
    {
        $this->expectException(InvalidArgumentException::class);
        FormConfigValidator::normalize('contact', self::base(['field_rules' => ['name' => 'required']]));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function configs(): iterable
    {
        yield 'minimal' => [self::base()];
        yield 'everything' => [self::base([
            'name' => '  Contact us ', 'subject' => 'Hello', 'success_redirect' => 'https://example.com/thanks',
            'captcha_provider' => 'turnstile', 'require_api_key' => 1, 'geolocation_enabled' => true,
            'rate_limit_per_ip' => ['max' => 3, 'window_minutes' => 20], 'daily_limit' => 50,
            'blocked_patterns' => ['viagra', ' casino '], 'honeypot_field' => 'nickname', 'min_fill_seconds' => 4,
            'translations' => ['en' => ['subject' => 'Thanks'], 'pt-br' => ['subject' => 'Obrigado']], 'default_language' => 'en',
        ])];
        yield 'unicode name' => [self::base(['name' => 'Форма за контакт 📨'])];
        yield 'legacy flags' => [self::base(['turnstile' => true])];
    }

    /** @param array<string, mixed> $input */
    #[DataProvider('configs')]
    public function testNormalizationIsIdempotent(array $input): void
    {
        $once = FormConfigValidator::normalize('contact', $input);
        $twice = FormConfigValidator::normalize('contact', $once);

        $this->assertSame($once, $twice);
    }

    public function testUnknownKeysDoNotLeakIntoNormalizedConfig(): void
    {
        $config = FormConfigValidator::normalize('contact', self::base(['secret_debug' => 'x', '__proto__' => 'y']));

        $this->assertArrayNotHasKey('secret_debug', $config);
        $this->assertArrayNotHasKey('__proto__', $config);
    }
}

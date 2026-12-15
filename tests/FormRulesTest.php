<?php

declare(strict_types=1);

namespace formflow\Tests;

use formflow\FormRules;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class FormRulesTest extends TestCase
{
    public function testRequiredTypeLengthAndChoiceAreEnforced(): void
    {
        $rules = FormRules::fields("email | email | required | 40 |\ncount | number | optional | 3 |\ntopic | choice | required | 20 | Sales, Support");
        FormRules::validate(['email' => 'a@example.com', 'count' => '10', 'topic' => 'Sales'], $rules);
        $this->addToAssertionCount(1);
        foreach ([['topic' => 'Sales'], ['email' => 'not-email', 'topic' => 'Sales'], ['email' => 'a@example.com', 'count' => 'abc', 'topic' => 'Sales'], ['email' => 'a@example.com', 'topic' => 'Other'], ['email' => str_repeat('a', 50), 'topic' => 'Sales']] as $fields) {
            try {
                FormRules::validate($fields, $rules);
                self::fail('Invalid input should be rejected.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testFirstMatchingRouteAndDefault(): void
    {
        $rules = FormRules::routes("topic | Sales | sales@example.com | slack\ntopic | Sales | other@example.com | discord");
        self::assertSame(['recipient' => 'sales@example.com', 'channels' => ['slack']], FormRules::destination(['topic' => 'Sales'], $rules, 'default@example.com', ['generic']));
        self::assertSame(['recipient' => 'default@example.com', 'channels' => ['generic']], FormRules::destination(['topic' => 'Other'], $rules, 'default@example.com', ['generic']));
        $emailOnly = FormRules::routes('topic | Sales | sales@example.com | none');
        self::assertSame(['recipient' => 'sales@example.com', 'channels' => []], FormRules::destination(['topic' => 'Sales'], $emailOnly, 'default@example.com', ['generic']));
    }

    public function testInvalidRoutingAddressesAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        FormRules::routes('topic | Sales | not-an-email | slack');
    }

    public function testMalformedFieldConfigurationCannotSilentlyDisableValidation(): void
    {
        $this->expectException(InvalidArgumentException::class);
        FormRules::fields("email | email | required | 200 |\n\xff");
    }

    /** @return iterable<string, array{string}> */
    public static function malformedFieldRules(): iterable
    {
        yield 'duplicate name' => ["a | text | required | 5 |\na | text | optional | 5 |"];
        yield 'wrong column count' => ['a | text | required | 5'];
        yield 'unknown type' => ['a | date | required | 5 |'];
        yield 'bad requirement' => ['a | text | maybe | 5 |'];
        yield 'zero maximum' => ['a | text | required | 0 |'];
        yield 'maximum too large' => ['a | text | required | 10001 |'];
        yield 'choice without options' => ['a | choice | required | 5 |'];
        yield 'text with options' => ['a | text | required | 5 | x'];
        yield 'invalid name' => ['1a | text | required | 5 |'];
        yield 'too many lines' => [implode("\n", array_fill(0, 101, 'a | text | required | 5 |'))];
        yield 'overlong line' => ['a | text | required | 5 | ' . str_repeat('x', 2000)];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('malformedFieldRules')]
    public function testMalformedFieldRulesAreRejected(string $rules): void
    {
        $this->expectException(InvalidArgumentException::class);
        FormRules::fields($rules);
    }

    /** @return iterable<string, array{string}> */
    public static function malformedRoutes(): iterable
    {
        yield 'wrong column count' => ['topic | Sales | a@example.com'];
        yield 'empty value' => ['topic |  | a@example.com | slack'];
        yield 'unknown channel' => ['topic | Sales | a@example.com | carrier-pigeon'];
        yield 'none mixed with channel' => ['topic | Sales | a@example.com | none, slack'];
        yield 'no recipient and no channel' => ['topic | Sales | | '];
        yield 'invalid field name' => ['bad name | Sales | a@example.com | slack'];
        yield 'overlong value' => ['topic | ' . '' . str_repeat('x', 501) . ' | a@example.com | slack'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('malformedRoutes')]
    public function testMalformedRoutesAreRejected(string $rules): void
    {
        $this->expectException(InvalidArgumentException::class);
        FormRules::routes($rules);
    }

    public function testBlankLinesAndCrLfAreIgnoredAndRulesAreParsedConsistently(): void
    {
        $text = "\r\n email | email | optional | 40 |\r\n\r\n";
        $first = FormRules::fields($text);

        self::assertCount(1, $first);
        self::assertSame($first, FormRules::fields($text));
        self::assertSame([], FormRules::fields(''));
        self::assertSame([], FormRules::routes("  \n "));
    }

    public function testOptionalEmptyFieldSkipsTypeChecksButRequiredWhitespaceFails(): void
    {
        $rules = FormRules::fields("phone | number | optional | 10 |\nname | text | required | 10 |");
        FormRules::validate(['name' => 'Ada'], $rules);
        FormRules::validate(['name' => 'Ada', 'phone' => ''], $rules);
        $this->addToAssertionCount(1);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('required');
        FormRules::validate(['name' => ''], $rules);
    }

    public function testNumberRejectsNonFiniteAndAcceptsDecimals(): void
    {
        $rules = FormRules::fields('amount | number | required | 20 |');
        foreach (['12', '-3.5', '1e3'] as $value) {
            FormRules::validate(['amount' => $value], $rules);
        }
        $this->addToAssertionCount(3);
        foreach (['1e999', 'NaN', '0x1A', '12abc'] as $value) {
            try {
                FormRules::validate(['amount' => $value], $rules);
                self::fail('Rejected value expected: ' . $value);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testMaximumLengthCountsCharactersNotBytes(): void
    {
        $rules = FormRules::fields('name | text | required | 3 |');
        FormRules::validate(['name' => 'Ана'], $rules);
        $this->expectException(InvalidArgumentException::class);
        FormRules::validate(['name' => 'Анна!'], $rules);
    }

    public function testRoutingMatchIgnoresCaseAndAcceptsAnySelectedOption(): void
    {
        $rules = FormRules::routes('topic | Sales | sales@example.com | slack');

        foreach (['sales', ' SALES ', 'Support, Sales', 'support,sales'] as $value) {
            self::assertSame('sales@example.com', FormRules::destination(['topic' => $value], $rules, 'default@example.com', [])['recipient'], $value);
        }
        foreach (['Sale', 'Salesman', ''] as $value) {
            self::assertSame('default@example.com', FormRules::destination(['topic' => $value], $rules, 'default@example.com', [])['recipient'], $value);
        }
        self::assertSame('default@example.com', FormRules::destination([], $rules, 'default@example.com', [])['recipient']);
    }

    public function testRouteWithoutRecipientOrChannelsInheritsTheFormDefaults(): void
    {
        $channelsOnly = FormRules::routes('topic | Sales | | slack, slack');
        self::assertSame(['recipient' => 'default@example.com', 'channels' => ['slack']], FormRules::destination(['topic' => 'Sales'], $channelsOnly, 'default@example.com', ['discord']));

        $recipientOnly = FormRules::routes('topic | Sales | sales@example.com |');
        self::assertSame(['recipient' => 'sales@example.com', 'channels' => ['discord']], FormRules::destination(['topic' => 'Sales'], $recipientOnly, 'default@example.com', ['discord']));
    }

    public function testNonStringRuleInputIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        FormRules::fields(['ok | text | required | 5 |', 42]);
    }
}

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
}

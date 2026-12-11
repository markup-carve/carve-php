<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use MarkupCarve\Carve\Option\RuleState;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\TestCase;

/**
 * Allowed losses are `DiagnosticCode` cases; rule names are checked when the options are built (carve#8042 F2).
 */
final class TypedLossCodesTest extends TestCase
{
    public function testAnAllowedLossLeavesTheRecord(): void
    {
        $source = "[a](javascript:alert(1))\n";
        $options = new Options(allowLosses: [DiagnosticCode::DestinationDenied]);
        self::assertSame([DiagnosticCode::DestinationDenied], $options->allowLosses);
        self::assertContains('destination-denied', Carve::renderWithDiagnostics($source)->codes());
        self::assertNotContains('destination-denied', Carve::renderWithDiagnostics($source, $options)->codes());
    }

    public function testAStringOrANonLossCodeIsRefused(): void
    {
        foreach ([['destination-denied'], [DiagnosticCode::BareHtmlTag]] as $codes) {
            try {
                // @phpstan-ignore argument.type
                new Options(allowLosses: $codes);
                self::fail('expected a refusal');
            } catch (CarveOptionError $error) {
                self::assertSame('allowLosses', $error->option);
            }
        }
    }

    public function testAnUnknownRuleNameIsRefusedWhenTheOptionsAreBuilt(): void
    {
        self::assertSame(RuleState::Off, (new Options(rules: ['bare-html-tag' => RuleState::Off]))->rules['bare-html-tag']);
        $this->expectException(CarveOptionError::class);
        $this->expectExceptionMessage('invalid rule no-such-rule');
        new Options(rules: ['no-such-rule' => RuleState::Off]);
    }
}

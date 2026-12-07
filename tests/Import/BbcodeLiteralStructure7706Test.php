<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Generated\Option\ImportFormat;
use MarkupCarve\Carve\Generated\Option\PhpImport;
use MarkupCarve\Carve\Generated\Options;
use PHPUnit\Framework\TestCase;

/**
 * C2-T-077: a structural tag without its required parent remains literal and cannot close a valid ancestor.
 */
final class BbcodeLiteralStructure7706Test extends TestCase
{
    public function testRejectedCellDoesNotCloseItsParentCell(): void
    {
        $result = Carve::importDocument(
            '[table][tr][td]x[td]y[/td]z[/td][/tr][/table]',
            null,
            new PhpImport(ImportFormat::Bbcode),
        );

        $this->assertSame("| x[td]y[/td]z |\n", $result->source);
        $this->assertSame([], $result->diagnostics);
    }

    public function testLiteralizedChildrenDoNotLeaveLosses(): void
    {
        $result = Carve::importDocument(
            '[b][color=red]x[/color]',
            new Options(strictLosses: true),
            new PhpImport(ImportFormat::Bbcode),
        );

        $this->assertSame("\\[b]\\[color=red]x\\[/color]\n", $result->source);
        $this->assertSame([], $result->diagnostics);
    }

    public function testUnknownCloserAfterRestoredTagRemainsVisible(): void
    {
        $result = Carve::importDocument(
            '[tr][foo]x[/tr][/foo]',
            null,
            new PhpImport(ImportFormat::Bbcode),
        );

        $this->assertSame('<p>[tr][foo]x[/tr][/foo]</p>', Carve::render($result->source));
        $this->assertSame([], $result->diagnostics);
    }
}

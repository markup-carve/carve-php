<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class LineEndReadbackTest extends TestCase
{
    public function testCarriageReturnAtRowEnd(): void
    {
        foreach (['csv', 'tsv'] as $format) {
            $open = "{table}\n```" . $format . "\n";
            $quoted = $open . "\"x\r\"\n```\n";
            $this->assertSame($quoted, Carve::format($quoted));
            $result = Carve::formatWithDiagnostics($open . "x\r");
            $this->assertSame($open . "x\r\n```\n", $result->source);
            $this->assertSame(['unclosed-code-fence', 'field-unspellable'], $result->codes());
            $this->assertSame(str_repeat('/children/0', 6) . '/value', $result->diagnostics[1]->path);
        }
    }

    public function testCarriageReturnExposesClosingFence(): void
    {
        $result = Carve::formatWithDiagnostics("{table}\n```csv\n```\r");
        $this->assertSame(
            ['/children/0', '/children/0/columns', '/children/0/children/0'],
            array_column($result->diagnostics, 'path'),
        );
    }

    public function testIndependentTextLosses(): void
    {
        $result = Carve::formatWithDiagnostics("\r\r\n\r");
        $this->assertSame(
            ['/children/0/children/0/value', '/children/0/children/2/value'],
            array_column($result->diagnostics, 'path'),
        );
    }

    public function testImageBecomesBlockAfterSeparateLineDisappears(): void
    {
        $result = Carve::formatWithDiagnostics("![]()\n\r");
        $this->assertSame("![]()\n\r\n", $result->source);
        $this->assertSame(['field-unspellable', 'field-unspellable'], $result->codes());
        $this->assertSame(['/children/0', '/children/0/children/2/value'], array_column($result->diagnostics, 'path'));
    }

    public function testAttributeLineLosesItsHost(): void
    {
        $result = Carve::formatWithDiagnostics("{x}\n\r");
        $this->assertSame("{x}\n\r\n", $result->source);
        $this->assertSame(['field-unspellable', 'field-unspellable'], $result->codes());
        $this->assertSame(['/children/0/attrs', '/children/0/children/0/value'], array_column($result->diagnostics, 'path'));

        $list = Carve::formatWithDiagnostics("> - {x}\n> - \r");
        $this->assertSame(['/children/0/children/0/children/1/children/0/children/0'], array_column($list->diagnostics, 'path'));
    }

    public function testCaptionLossBelongsToCaptionText(): void
    {
        $result = Carve::formatWithDiagnostics(":::figure\nx\n:::\n^ a\r");
        $this->assertSame("::: figure\nx\n:::\n^ a\r\n", $result->source);
        $this->assertSame(['field-unspellable'], $result->codes());
        $this->assertSame('/children/0/caption/children/0/children/0/value', $result->diagnostics[0]->path);
    }

    public function testSnippetNeedsContentAfterReadback(): void
    {
        $input = '{$v}: ' . "\r";
        $result = Carve::formatWithDiagnostics($input);
        $this->assertSame($input . "\n", $result->source);
        $this->assertSame(['structure-unspellable'], $result->codes());
        $this->assertSame('/children/0', $result->diagnostics[0]->path);
        $this->assertSame(['field-unspellable'], Carve::formatWithDiagnostics($input . "\r")->codes());
    }

    public function testEscapedSpaceBecomesTerminal(): void
    {
        foreach (["\\ \r", "\\ \r\r\n"] as $source) {
            $result = Carve::formatWithDiagnostics($source);
            $this->assertSame("\u{00A0}\n", $result->source);
            $this->assertSame(['structure-unspellable', 'field-unspellable'], $result->codes());
            $this->assertSame(
                ['/children/0/children/0', '/children/0/children/1/value'],
                array_column($result->diagnostics, 'path'),
            );
        }
        $this->assertSame("a\\ \rb\n", Carve::format("a\\ \rb"));
    }
}

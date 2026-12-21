<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class WriterBlockContextTest extends TestCase
{
    public function testLazyCodeInQuotedItem7568(): void
    {
        $result = Carve::formatWithDiagnostics("> - `\n- `");
        self::assertSame([], $result->codes());
        self::assertSame("> - `\n- `\n", $result->source);
        self::assertSame($result->source, Carve::format($result->source));
    }

    public function testLazyCodeInFootnote7568(): void
    {
        $result = Carve::formatWithDiagnostics("[^x]: x\n- ```\n- ```");
        self::assertSame([], $result->codes());
        self::assertSame("[^x]: x\n- ```\n- ```\n", $result->source);
        self::assertSame($result->source, Carve::format($result->source));
    }

    public function testMultilineImageLabel7571(): void
    {
        $result = Carve::formatWithDiagnostics("![][\nb]");
        self::assertSame([], $result->codes());
        self::assertSame("![][\nb]\n", $result->source);
        self::assertSame($result->source, Carve::format($result->source));
    }

    public function testTypedLeadAfterInclude7573(): void
    {
        $result = Carve::formatWithDiagnostics("- {{ a }}\n---a");
        self::assertSame([], $result->codes());
        self::assertSame("- {{ a }}\n---a\n", $result->source);
        self::assertSame($result->source, Carve::format($result->source));
    }

    public function testTypedLeadAfterBreak7573(): void
    {
        $result = Carve::formatWithDiagnostics("- ***\n---l");
        self::assertSame([], $result->codes());
        self::assertSame("- ***\n---l\n", $result->source);
        self::assertSame($result->source, Carve::format($result->source));
    }

    public function testCaptionLineInMath7577(): void
    {
        $result = Carve::formatWithDiagnostics("\$```\n^ n\n-```");
        self::assertSame([], $result->codes());
        self::assertSame("\$`\n^ n\n-`\n", $result->source);
        self::assertSame($result->source, Carve::format($result->source));
    }

    public function testDefinitionLineInCode7577(): void
    {
        $result = Carve::formatWithDiagnostics("\t[x]: u\n-```\n[x]: u\n-```");
        self::assertSame([], $result->codes());
        self::assertSame("\\[x]: u\n-`\n[x]: u\n-`\n", $result->source);
        self::assertSame($result->source, Carve::format($result->source));
    }

    public function testCaptionLineInCode7577(): void
    {
        $result = Carve::formatWithDiagnostics("`\n^ x\n`");
        self::assertSame([], $result->codes());
        self::assertSame("`\n^ x\n`\n", $result->source);
        self::assertSame($result->source, Carve::format($result->source));
    }

    public function testFinalCaretInMath7577(): void
    {
        $result = Carve::formatWithDiagnostics("\$`\n^ `");
        self::assertSame([], $result->codes());
        self::assertSame("\$`\n^ `\n", $result->source);
        self::assertSame($result->source, Carve::format($result->source));
    }

    public function testIndentedFootnoteWithCaret7580(): void
    {
        $result = Carve::formatWithDiagnostics("\t[^x]: n\n^ :");
        self::assertSame([], $result->codes());
        self::assertSame("[^x]\\: n\n\\^ :\n", $result->source);
        self::assertSame($result->source, Carve::format($result->source));
    }

    public function testPunctuationAfterEllipsis7594(): void
    {
        $result = Carve::formatWithDiagnostics('/{\\//}/....');
        self::assertSame([], $result->codes());
        self::assertSame("/{\\//}/....\n", $result->source);
        self::assertSame($result->source, Carve::format($result->source));
    }

    public function testCommentAfterFencedQuote7611(): void
    {
        $result = Carve::formatWithDiagnostics("- ::: >\n%%%");
        self::assertSame(['unclosed-container-fence', 'unclosed-comment-fence'], $result->codes());
        self::assertSame("- ::: >\n  :::\n%%%\n%%%\n", $result->source);
        self::assertSame($result->source, Carve::format($result->source));
    }

    public function testContentBomBeforePipes7615(): void
    {
        $result = Carve::formatWithDiagnostics("\n\u{FEFF}||\n^ a\n>");
        self::assertSame([], $result->codes());
        self::assertSame("\n\u{FEFF}||\n\\^ a\n>\n", $result->source);
        self::assertSame($result->source, Carve::format($result->source));
    }

    public function testContentBomBeforeLazyMarker7615(): void
    {
        $result = Carve::formatWithDiagnostics("\n\u{FEFF}||\n^ a\n- a");
        self::assertSame([], $result->codes());
        self::assertSame("\n\u{FEFF}||\n\\^ a\n- a\n", $result->source);
        self::assertSame($result->source, Carve::format($result->source));
    }

    public function testContentBomBeforeDash7616(): void
    {
        $result = Carve::formatWithDiagnostics("\n\u{FEFF}--.");
        self::assertSame([], $result->codes());
        self::assertSame("\n\u{FEFF}--.\n", $result->source);
        self::assertSame($result->source, Carve::format($result->source));
    }

    public function testSourceBackedImageLabel7571(): void
    {
        $parsed = Carve::parseWithLayout("![][\nb]");
        $result = Carve::writeWithDiagnostics($parsed->tree, null, $parsed->layout);
        self::assertSame([], $result->codes());
        self::assertSame("![][\nb]\n", $result->source);
    }

    public function testTypedLeadAfterFencedQuote7573(): void
    {
        $source = "- ::: >\n  a\n  :::\n---l\n";
        self::assertSame($source, Carve::format($source));
    }

    public function testTypedLeadAfterFallbackParagraph7573(): void
    {
        $list = Carve::parse('- item')->children[0];
        self::assertInstanceOf(ListNode::class, $list);
        $extension = new BlockExtension([], 'example.item', Carve::parse('fallback')->children, '1');
        $item = $list->children[0]->withChildren([$extension]);
        $document = new Document([$list->withChildren([$item]), Carve::parse(' ---yaml')->children[0]]);
        $result = Carve::writeWithDiagnostics($document);
        self::assertCount(2, Carve::parse($result->source)->children);
    }
}

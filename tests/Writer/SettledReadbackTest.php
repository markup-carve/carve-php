<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Highlight;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\Strike;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Node\Underline;
use MarkupCarve\Carve\Ast\Value\DocumentExtensionsItem;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class SettledReadbackTest extends TestCase
{
    public function testAnExposedConstructRollsBackTheWholeRound(): void
    {
        $this->assertSame(
            "\\<z>\\<a><b> {k=(=x<x:y>}\n\\<z> end=\\<a>\n",
            Carve::format("<z><a><b> {k=(=x<x:y>}\n<z> end=<a>"),
        );
        $this->assertSame("\\<z> \\_a _b {k=<b>{_.x_}\n", Carve::format('<z> _a _b {k=<b>{_.x_}'));
        $this->assertSame("\\<z> \\_a _b {_. {k=<b>x_}\n", Carve::format('<z> _a _b {_. {k=<b>x_}'));
    }

    public function testIndependentPairsStillBatchBesideAnAttribute(): void
    {
        $this->assertSame(
            str_repeat('\_a ', 100) . "end_ {k=x_y}\n",
            Carve::format(str_repeat('_a ', 100) . 'end_ {k=x_y}'),
        );
    }

    public function testIndependentChainsAndTagPrefixesSurviveReplay(): void
    {
        $this->assertSame(
            str_repeat('\_a ', 100) . 'end_ ' . str_repeat('\~a ', 100) . "end~ {k=a/b}\n",
            Carve::format(str_repeat('_a ', 100) . 'end_ ' . str_repeat('~a ', 100) . 'end~ {k=a/b}'),
        );
        $this->assertSame(
            str_repeat('\<i>', 640) . ' {k="<i>"}' . "\n",
            Carve::format(str_repeat('<i>', 640) . ' {k="<i>"}'),
        );
    }

    public function testEachFallbackBlockKeepsItsOwnPath(): void
    {
        $x = new Paragraph([new Text('_x_ <b>')]);
        $y = new Paragraph([new Text('_y_ <c>')]);
        $first = new BlockExtension([], 'org.x.box', [$x, $y], '1');
        $definition = new LinkReferenceDefinition('/a b', 'a b', 'link');
        $last = new BlockExtension([], 'org.x.box', [new Paragraph([new Text('_z_ <d>')])], '1');
        $extension = new DocumentExtensionsItem('org.x.box', false, '1', []);
        $result = Carve::writeWithDiagnostics(new Document([$first, $definition, $last], extensions: [$extension]));
        $this->assertSame("\\_x_ \\<b>\n\n\\_y_ \\<c>\n\n[a b]: /a b\n\n\\_z_ \\<d>\n", $result->source);
    }

    public function testFallbackIsWrittenAsCoreContent(): void
    {
        $fallback = new Paragraph([new Text('_x_ <b>')]);
        $block = new BlockExtension([], 'org.x.box', [$fallback], '1');
        $extension = new DocumentExtensionsItem('org.x.box', false, '1', []);
        $result = Carve::writeWithDiagnostics(new Document([$block], extensions: [$extension]));
        $this->assertSame("\\_x_ \\<b>\n", $result->source);
        $this->assertSame(['/children/0'], array_column($result->diagnostics, 'path'));
    }

    public function testQuotedTitleUsesTheCombinedText(): void
    {
        $title = [new Strong([new Text('abc')]), new Text(' _x_')];
        $block = new CodeBlock("x\n", syntax: 'r', title: $title);
        $result = Carve::writeWithDiagnostics(new Document([$block]));
        $this->assertSame("```r \"abc \\_x_\"\nx\n```\n", $result->source);
        $this->assertCount(1, $result->diagnostics);
    }

    public function testSurvivingPairsKeepOnlyTheWrapperLoss(): void
    {
        $inner = [new Text('/'), new Underline([new Text('/'), new Code('x')])];
        foreach ([new Highlight($inner), new Strike($inner)] as $pair) {
            $wrapper = new SmallCaps([new Text('a'), new Underline([new Text('a'), $pair])]);
            $result = Carve::writeWithDiagnostics(new Document([new Paragraph([$wrapper])]));
            $this->assertSame(['/children/0/children/0'], array_column($result->diagnostics, 'path'));
        }
    }
}

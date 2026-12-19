<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Enum\SmartPunctuationKind;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SmartPunctuation;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\TestCase;

final class TypedLeadBoundaryTest extends TestCase
{
    public function testNestedCommentMarkersEndTheBlankRun(): void
    {
        foreach (["  %%%\n\n  %%%", "\n  %%%"] as $comment) {
            $input = "- ::: |\n$comment\n---l\nvisible";
            self::assertStringEndsWith("<p>—l\nvisible</p>", Carve::render($input));
        }
    }

    public function testInlineSuffixRulesOutMetadata(): void
    {
        foreach (['%%%', '```'] as $mark) {
            $input = "- $mark\n  $mark\n\n---l[x](t)\n";
            self::assertSame($input, Writer::format($input));
        }
    }

    public function testFormatNameCanSpanAdjacentTextNodes(): void
    {
        $list = Carve::parse("- q\n")->children[0];
        $dash = new SmartPunctuation(SmartPunctuationKind::EmDash, '---', '—');
        $paragraph = new Paragraph([$dash, new Text('ya'), new Text('ml')]);
        $result = Carve::writeWithDiagnostics(new Document([$list, $paragraph]));
        self::assertSame([], $result->codes());
        self::assertSame(" - q\n\n ---yaml\n", $result->source);
    }
}

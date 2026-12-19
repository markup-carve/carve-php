<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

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
}

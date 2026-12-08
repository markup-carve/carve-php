<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Block;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Ports 0.1.18 AVerseCommentSpanLeavesTheStanzaAsItWasTest and CommentSpanBlankOwnershipFollowUpsTest:
 * a blank line held in an open comment block of a line block ends the stanza, so an unowned line after it
 * closes the container (C2-B-024, C2-B-111, C2-B-113).
 */
final class LineBlockCommentContainerExitTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function cases(): array
    {
        return [
            'blank before the S1 line' => [
                "- ::: |\n  x\n  %%%\n\nb\n",
                "<ul>\n  <li>\n    <div class=\"line-block\">\n      <p>x</p>\n    </div>\n  </li>\n</ul>\n<p>b</p>",
            ],
            'marked blank inside an open quote span' => [
                "> ::: |\n> x\n> %%%\n>\nb\n",
                "<blockquote>\n  <div class=\"line-block\">\n    <p>x</p>\n  </div>\n</blockquote>\n<p>b</p>",
            ],
            'lazy comment line joins the open span' => [
                "> ::: |\n> x\n> %%%\n%% c\n",
                "<blockquote>\n  <div class=\"line-block\">\n    <p>x</p>\n  </div>\n</blockquote>",
            ],
            'blank in an open span loosens the list' => [
                "- ::: |\n  %%%\n\n- b\n",
                "<ul>\n  <li>\n    <div class=\"line-block\">\n\n    </div>\n  </li>\n  <li><p>b</p></li>\n</ul>",
            ],
        ];
    }

    #[DataProvider('cases')]
    public function testTheLineAfterTheSpan(string $source, string $expected): void
    {
        self::assertSame($expected, trim(Carve::render($source)));
    }

    public function testLazyCommentLineIsBodyText(): void
    {
        $json = Engine::toJson("> ::: |\n> x\n> %%%\n%% c\n");

        self::assertStringContainsString('"type":"comment","value":"%% c"', $json);
    }
}

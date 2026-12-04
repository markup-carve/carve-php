<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Djot has table captions, but a caret line after any other block is paragraph text.
 */
final class DjotCaretAfterBlocks6601Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function caretFollowers(): iterable
    {
        yield 'image' => ["![i](u)\n^ cap\n", "![i](u)\n\\^ cap\n"];
        yield 'image after blank' => ["![i](u)\n\n^ cap\n", "![i](u)\n"];
        yield 'paragraph' => ["word\n^ cap\n", "word\n\\^ cap\n"];
        yield 'quoted image' => ["> ![i](u)\n> ^ cap\n", "> ![i](u)\n> \\^ cap\n"];
        yield 'lazy quoted line' => ["> word\n^ cap\n", "> word\n"];
        yield 'lazy quoted tab line' => ["> word\n^\tcap\n", "> word\n"];
        yield 'heading' => ["# Title\n^ cap\n", "= Title\n"];
        yield 'code block' => ["```\nx\n```\n^ cap\n", "```\nx\n```\n"];
        yield 'orphan after paragraph' => ["word\n\n^ cap\nnext\n", "word\n"];
        yield 'table caption' => ["| a |\n|---|\n^ cap\n", "|= a |\n^ cap\n"];
        yield 'table caption with tab' => ["| a |\n|---|\n^\tcap\n", "|= a |\n^ cap\n"];

        yield 'table caption continuation with tab' => [
            "| a |\n|---|\n^ cap\n^\tmore\n",
            "|= a |\n^ cap\n  ^\tmore\n",
        ];

        yield 'table caption after blank' => ["| a |\n|---|\n^ cap\n\n^\tmore\n", "|= a |\n^ more\n"];
        yield 'table caption after comment' => ["| a |\n{% x %}\n^ cap\n", "| a |\n^ cap\n"];
        yield 'table caption after comments' => ["| a |\n{% x %}\n{% y %}\n^ cap\n", "| a |\n^ cap\n"];
        yield 'image follower after comment' => ["![i](u)\n{% x %}\n^ cap\n", "![i](u)\n\\^ cap\n"];
        yield 'abbreviation-looking text' => ["*[ab]: meaning\n^ a\n", "\\*[ab]: meaning\n\\^ a\n"];

        yield 'abbreviation-looking text after paragraph' => [
            "word\n\n*[ab]: meaning\n^ a\n",
            "word\n\n\\*[ab]: meaning\n\\^ a\n",
        ];

        yield 'orphan caption before percent text' => ["^ cap\n%%% hi\nnext\n", "\n"];

        yield 'table before percent fence' => [
            "| a |\n|---|\n%%%\nhidden\n%%%\n^ cap\n",
            "|= a |\n\n\\%%%\nhidden\n\\%%%\n\\^ cap\n",
        ];

        yield 'table before percent line' => [
            "| a |\n|---|\n%%% hi\n^ cap\n",
            "|= a |\n\n\\%%% hi\n\\^ cap\n",
        ];

        yield 'paragraph before percent fence' => [
            "word\n%%%\nhidden\n%%%\n^ cap\n",
            "word\n\\%%%\nhidden\n\\%%%\n\\^ cap\n",
        ];

        yield 'table comment before caption continuation' => [
            "| a |\n|---|\n{% x %}\n^ cap\n  more\n",
            "|= a |\n^ cap\n  more\n",
        ];

        yield 'table comment and blank before caption continuation' => [
            "| a |\n|---|\n{% x %}\n\n^ cap\n  more\n",
            "|= a |\n^ cap\n  more\n",
        ];

        yield 'comment inside caption continuation' => [
            "| a |\n|---|\n^ cap\n{% x %}  more\n",
            "|= a |\n^ cap\n  {%%}  more\n",
        ];

        yield 'indented comment inside caption continuation' => [
            "| a |\n|---|\n^ cap\n  {% x %}  more\n",
            "|= a |\n^ cap\n  {%%}  more\n",
        ];

        yield 'pipe rows continue a caption' => [
            "| a |\n|---|\n^ cap\n| b |\n|---|\n",
            "|= a |\n^ cap\n  \\| b |\n  \\|—|\n",
        ];

        yield 'pipe rows continue a caption after a comment' => [
            "| a |\n|---|\n{% x %}\n^ cap\n| b |\n|---|\n",
            "|= a |\n^ cap\n  \\| b |\n  \\|—|\n",
        ];

        yield 'indented pipe row continues a caption' => [
            "| a |\n|---|\n^ cap\n  | b |\n",
            "|= a |\n^ cap\n  \\| b |\n",
        ];

        yield 'blank before caret after definition-looking text' => [
            "*[ab]: meaning\n\n^ cap\n",
            "\\*[ab]: meaning\n",
        ];

        yield 'blank before caret after table and definition-looking text' => [
            "| a |\n|---|\n*[ab]: meaning\n\n^ cap\n",
            "|= a |\n\n\\*[ab]: meaning\n",
        ];

        yield 'blank before caret after image and definition-looking text' => [
            "![i](u)\n\n*[ab]: meaning\n\n^ cap\n",
            "![i](u)\n\n\\*[ab]: meaning\n",
        ];

        yield 'two blanks before tab caret after definition-looking text' => [
            "*[ab]: meaning\n\n\n^\tcap\n",
            "\\*[ab]: meaning\n",
        ];
    }

    #[DataProvider('caretFollowers')]
    public function testCaretKeepsItsDjotMeaning(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ['from' => 'djot'])->source);
    }
}

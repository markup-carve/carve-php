<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Html\SimpleParagraph;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SimpleParagraphTest extends TestCase
{
    /**
     * Literal paragraphs that bypass the scanner.
     *
     * @return array<string, array{string}>
     */
    public static function literalSource(): array
    {
        return [
            'trailing space' => ["x x \n"],
            'underscore and Unicode' => ["_a 中e\u{0301}\n"],
            'literal delimiter runs' => ["abc//def ////\n"],
            'escaped slash and backslash' => ["path \\\\ \\/\n"],
            'code with other backtick runs' => ["`a``b` `` x ` y ``\n"],
        ];
    }

    #[DataProvider('literalSource')]
    public function testAcceptedSourceMatchesFullRender(string $source): void
    {
        $html = (new SimpleParagraph())->render($source);
        self::assertNotNull($html);
        self::assertSame(Carve::render($source, ...Opts::render(['strictLosses' => false])), $html);
    }

    /**
     * Sources that require block or inline parsing.
     *
     * @return array<string, array{string}>
     */
    public static function otherSource(): array
    {
        return [
            'paragraph break' => ["a\n\nb\n"],
            'include' => ["{{ part.crv }}\n"],
            'inline pair' => ["/word/\n"],
            'line block' => ["::: |\nx\n:::"],
            'unclosed code fence' => ["```\n"],
        ];
    }

    #[DataProvider('otherSource')]
    public function testOtherSourceUsesTheParser(string $source): void
    {
        self::assertNull((new SimpleParagraph())->render($source));
    }

    public function testBacktickIndexBelongsToOneSource(): void
    {
        $reader = new SimpleParagraph();
        $full = Opts::render(['strictLosses' => false]);
        foreach (["`a`\n", "x`\n", "``b``\n"] as $source) {
            self::assertSame(Carve::render($source, ...$full), $reader->render($source));
        }
    }
}

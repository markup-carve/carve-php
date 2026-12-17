<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class DjotLazyFence7517Test extends TestCase
{
    public function testLazyLineContinuesTheTaskParagraphAfterTheQuoteEnds(): void
    {
        $input = "- [ ] - > ```\n    code\n ```\n after\nlazy\n";
        $expected = "- [ ] - > ```\n        > ```\n\n  code\n  `\n  after\n  lazy`\n";

        $this->assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }

    public function testReplacementListKeepsItsOwnParagraph(): void
    {
        $input = "- [ ] - a\n   1. text\n      ~~~\nlazy\n";
        $expected = "- [ ] - a\n\n  . text\n    ~~~\n    lazy\n";

        $this->assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }

    public function testAttributeBlockDoesNotStartAParagraph(): void
    {
        $input = "- - ~~~\n  {.red\n    }\n  ~~~\nlazy\n";
        $expected = "- - ```\n    ```\n\n  {.red}\n  ```\n  ```\n\nlazy\n";

        $this->assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }

    public function testCompleteAttributeBeforeTheNextFence(): void
    {
        $input = "- [ ] - ~~~\n    {.red}\n  ~~~\nlazy\n";
        $expected = "- [ ] - ```\n        ```\n\n  {.red}\n  ```\n  ```\n\nlazy\n";

        $this->assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }

    public function testEmptyReferenceLabelBeforeTheNextFence(): void
    {
        $input = "- [ ] - ~~~\n    []: url\n  ~~~\nlazy\n";
        $expected = "- [ ] - ```\n        ```\n\n  ```\n  ```\n\nlazy\n";

        $this->assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }

    public function testReferenceAfterInlineFenceStaysOutside(): void
    {
        $input = "- - ~~~\n  code\n  ~~~\n[l]:url\n\n[x][l]\n";
        $expected = "- - ```\n    ```\n\n  code\n  ~~~\n\n[x](url)\n";

        $this->assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }

    public function testMultilineCommentBeforeTheNextFence(): void
    {
        $input = "- - ~~~\n  {% comment\n    %}\n  ~~~\nlazy\n";
        $expected = "- - ```\n    ```\n\n  ```\n  ```\n\nlazy\n";

        $this->assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }

    public function testLooseSiblingAfterLazyLine(): void
    {
        $input = "- [ ] - > ```\n    code\n ```\n after\nlazy\n\n- [ ] next\n";
        $expected = "- [ ] - > ```\n        > ```\n\n  code\n  `\n  after\n  lazy`\n\n- [ ] next\n";

        $this->assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }

    public function testInlineCommentContinuesCode(): void
    {
        $input = "- [ ] - > ```\n    code\n ```\n after\nlazy\n{%hi%} text\n";
        $expected = "- [ ] - > ```\n        > ```\n\n  code\n  `\n  after\n  lazy\n  {%hi%} text`\n";

        $this->assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }

    public function testLaterParagraphCanTakeLazyText(): void
    {
        $input = "- - ~~~\n  code\n  ~~~\nlazy\n\n  second\nmore\n";
        $expected = "- - ```\n    ```\n\n  code\n  ~~~\n  lazy\n\n  second\n  more\n";

        $this->assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }
}

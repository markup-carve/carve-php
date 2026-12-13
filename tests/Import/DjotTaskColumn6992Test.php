<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class DjotTaskColumn6992Test extends TestCase
{
    public function testDescriptionBlockLeavesTheTaskMarkerColumn(): void
    {
        $input = "- [ ] : ```\n      ```\n  - ```\n    text\n    ```\n";
        $expected = "- [ ] :: %%\n      : ```\n        ```\n\n  ```\n  - ```\n  text\n  ```\n";

        $this->assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }

    public function testQuoteBlockClosesAtTheTaskContentColumn(): void
    {
        $input = "- [ ] > - ```\n         > j\nend\n";
        $expected = "- [ ] > - ```\n  >    j\n  >   ```\n\nend\n";

        $this->assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }

    public function testQuoteParagraphAfterNestedFenceStaysTogether(): void
    {
        $input = "- [ ] > - ```\n  >   code\n  >   ```\n  >\n  > p\nlazy\n";
        $expected = "- [ ] > - ```\n  >   ```\n  >\n  > code\n  > p\n  > lazy\n";

        $this->assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }

    public function testTaskListAfterEarlierBlocksKeepsTheFollowingBlock(): void
    {
        $input = "intro\n\n- [ ] > hi\n\nafter\n";

        $this->assertSame($input, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }

    public function testTaskLookingFenceContentStaysLiteral(): void
    {
        $input = "- [ ] ```\n  - [ ] > literal\n  ```\n";

        $this->assertSame($input, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }

    public function testQuotedParagraphsFollowDjotAfterNestedFence(): void
    {
        $input = "- [ ] > - ```\n  >   code\n  >   ```\n  >\n  > p\n  >\n  > q\n";
        $expected = "- [ ] > - ```\n  >   ```\n  >\n  > code\n  > p\n  > q\n";

        $this->assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }

    public function testSplitSiblingDoesNotJoinEarlierQuoteParagraphs(): void
    {
        $prefix = "- [ ] > - ```\n  >   code\n  >   ```\n  > p\n  >\n  > q\n";
        $plain = Carve::importDocument($prefix . "- [ ] plain\n", ...Opts::import(['from' => 'djot']))->source;
        $split = Carve::importDocument($prefix . "- [ ] : x\n", ...Opts::import(['from' => 'djot']))->source;

        $plainEarlier = strstr($plain, "\n- [ ] plain", true);
        $splitEarlier = strstr($split, "\n- [ ] :", true);
        $this->assertNotFalse($plainEarlier);
        $this->assertNotFalse($splitEarlier);
        $this->assertSame($plainEarlier, $splitEarlier);
    }
}

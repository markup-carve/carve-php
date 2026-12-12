<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Cli\Fixer;
use PHPUnit\Framework\TestCase;

final class ArrowUpgradeTest extends TestCase
{
    public function testLegacyArrowsInProseOnly(): void
    {
        $source = "a -> b, a <- b, a <-> b, a => b\n\n`->` \\-> -->\n\n```\n<-\n```\n";
        $counts = [];
        self::assertSame(
            "a --> b, a <-- b, a <--> b, a ==> b\n\n`->` \\-> -->\n\n```\n<-\n```\n",
            Fixer::fix($source, ['upgrade' => true], $counts),
        );
        self::assertSame(['legacy-arrow' => 4], $counts);
        self::assertSame($source, Fixer::fix($source, []));
    }
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

/**
 * Ports 0.1.18 StructuralAttributeOrderTest, reference above and below use.
 */
final class DefinitionLanguagePortTest extends TestCase
{
    public function testLinkDefinitionLanguageReachesResolvedLink(): void
    {
        $source = "[a][r]\n\n[r]: /u {:x}\n";

        self::assertSame('<p><a href="/u" lang="x">a</a></p>', Carve::toHtml($source));
    }

    public function testAuthoredReferenceLanguageWinsOverDefinitionLanguage(): void
    {
        $source = "[a][r]{lang=y}\n\n[r]: /u {:x}\n";
        self::assertSame('<p><a href="/u" lang="y">a</a></p>', Carve::toHtml($source));
        $image = "![a][r]{lang=y}\n\n[r]: /u {:x}\n";
        self::assertSame('<img src="/u" alt="a" lang="y">', Carve::toHtml($image));
    }

    public function testDefinitionLanguageAlsoReachesImage(): void
    {
        $source = "![a][r]\n\n[r]: /u {:x}\n";

        self::assertSame('<img src="/u" alt="a" lang="x">', Carve::toHtml($source));
    }
}

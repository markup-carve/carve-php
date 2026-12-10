<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\ImportTree;
use PHPUnit\Framework\TestCase;

/**
 * The 0.1 carve-grammars assertion tests/parse-test.js, empty language attributes use the canonical empty shorthand.
 */
final class EmptyLangPortTest extends TestCase
{
    public function testHtmlSpanKeepsExplicitEmptyLanguage(): void
    {
        $result = Carve::importDocument('<p><span lang="">text</span></p>');

        self::assertSame("[text]{:}\n", $result->source);
        self::assertSame('', ImportTree::array($result)['children'][0]['children'][0]['lang']);
        self::assertSame('<p><span lang="">text</span></p>', Carve::render($result->source));
    }
}

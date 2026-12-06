<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Attrs;
use PHPUnit\Framework\TestCase;

final class TypedAttributesBuilderTest extends TestCase
{
    public function testTypedBlockAttributesPreserveSemanticMergingAndSeparateLanguage(): void
    {
        $attrs = new Attrs();
        $attrs->id = 'intro';
        $attrs->classes = ['lead'];
        $attrs->lang = 'en';
        $attrs->setKey('ABBR', 'first');
        $attrs->setKey('abbr', 'second');

        $typed = $attrs->finishTyped();

        self::assertNotNull($typed);
        self::assertSame('intro', $typed->id);
        self::assertSame(['lead'], $typed->classes);
        self::assertSame([['ABBR', 'second']], $typed->keyValues);
        self::assertSame('en', $attrs->lang);
    }

    public function testTypedSpanKeepsDistinctSemanticSpellings(): void
    {
        $attrs = new Attrs();
        $attrs->setKey('ABBR', 'first');
        $attrs->setKey('abbr', 'second');

        self::assertSame([['ABBR', 'first'], ['abbr', 'second']], $attrs->finishTyped(span: true)?->keyValues);
    }

    public function testTypedAttributesRepairUntrustedBytesWithoutChangingLanguageOwnership(): void
    {
        $attrs = new Attrs();
        $attrs->id = "a\0b";
        $attrs->classes = ["c\0d"];
        $attrs->lang = "e\0n";
        $attrs->setKey('label', "v\0x");

        $typed = $attrs->finishTyped();

        self::assertNotNull($typed);
        self::assertSame('a�b', $typed->id);
        self::assertSame(['c�d'], $typed->classes);
        self::assertSame([['label', 'v�x']], $typed->keyValues);
        self::assertSame('e�n', $attrs->lang);
    }
}

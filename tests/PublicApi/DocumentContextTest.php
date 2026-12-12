<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Option\HeadingIds;
use PHPUnit\Framework\TestCase;

final class DocumentContextTest extends TestCase
{
    public function testOriginAndResolvedIdsBelongToOneDocument(): void
    {
        $first = Carve::parse("= Heading\n");
        $second = Carve::parse("text\n");
        $copy = $first->withChildren($first->children);

        self::assertSame("= Heading\n", TypedSources::origin($first)?->source);
        self::assertSame("text\n", TypedSources::origin($second)?->source);
        self::assertNull(TypedSources::origin($copy));
        self::assertSame(TypedSources::internal($first), TypedSources::internal($first));
        self::assertNotSame(TypedSources::internal($first), TypedSources::internal($copy));

        TypedSources::rememberResolvedHeadingIds($first, HeadingIds::Lower);
        self::assertNotNull(TypedSources::resolvedHeadingIds($first));
        self::assertNull(TypedSources::resolvedHeadingIds($second));
        self::assertNull(TypedSources::resolvedHeadingIds($copy));
        self::assertSame(Carve::write($first), Carve::write($copy));
    }

    public function testContextIsAbsentFromJson(): void
    {
        $doc = Carve::parse("text\n");
        self::assertStringNotContainsString('context', Carve::encodeTree($doc));
        $serialized = serialize($doc);
        self::assertStringNotContainsString('context', $serialized);
        $copy = unserialize($serialized);
        self::assertNull(TypedSources::origin($copy));
        self::assertSame(Carve::encodeTree($doc), Carve::encodeTree($copy));
    }
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Block\BlockParser;
use MarkupCarve\Carve\Block\TypedTreeSink;
use MarkupCarve\Carve\Inline\Chars;
use MarkupCarve\Carve\Inline\InlineContext;
use PHPUnit\Framework\TestCase;

final class TypedInlineContextTest extends TestCase
{
    public function testReadonlyDefinitionsFeedInlinePairingScope(): void
    {
        $source = "[guide]: https://example.test/\n*[abbr]: expansion\n";
        $sink = new TypedTreeSink($source);
        (new BlockParser($sink))->parse($source);

        self::assertNotNull($sink->root);
        self::assertTrue($sink->hasDefinition);
        $context = InlineContext::collectTyped($sink->root);
        self::assertArrayHasKey(Chars::fold('guide'), $context->linkKeys);
        self::assertSame('expansion', $context->abbreviations[Chars::fold('abbr')]);
    }
}

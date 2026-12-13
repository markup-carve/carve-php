<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Resolve;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Inline\InlineBuilder;
use MarkupCarve\Carve\Resolve\PlainText;
use PHPUnit\Framework\TestCase;

final class PlainTextNestedSource6692Test extends TestCase
{
    public function testSourceSpellingTraversesNestedBuilders(): void
    {
        $punctuation = new InlineBuilder(NodeType::SmartPunctuation, 'smart_punctuation');
        $punctuation->value = '--';
        $punctuation->text = '–';
        $wrapper = new InlineBuilder(NodeType::Emphasis, 'emphasis');
        $wrapper->children = [$punctuation];

        self::assertSame('--', PlainText::of([$wrapper], source: true));
        self::assertSame('–', PlainText::of([$wrapper]));
    }
}

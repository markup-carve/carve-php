<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ClosureTransform;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class InlineExtensionViewTest extends TestCase
{
    public function testNamedSlotReportsTheUnresolvedReferenceOnce(): void
    {
        $options = Opts::of(['extensions' => ['carve.term']]);
        $entries = Carve::lint(':term[[^x]]', $options);
        self::assertCount(1, $entries);
        self::assertSame('unresolved-footnote', $entries[0]->code->value);
        self::assertSame('/children/0/children/0/slots/text/0', $entries[0]->path);
        self::assertSame(6, $entries[0]->range?->startOffset);
        self::assertSame(10, $entries[0]->range->endOffset);
        self::assertSame([], Carve::lint(":term[[^x]]\n\n[^x]: note", $options));
    }

    public function testNamedSlotReportsAnUnattachedAttributeAtItsSource(): void
    {
        $entries = Carve::lint(':term[{x}]', Opts::of(['extensions' => ['carve.term']]));
        self::assertCount(1, $entries);
        self::assertSame('unattached-inline-attribute', $entries[0]->code->value);
        self::assertSame('/children/0/children/0', $entries[0]->path);
        self::assertSame(6, $entries[0]->range?->startOffset);
        self::assertSame(9, $entries[0]->range->endOffset);
    }

    public function testTextRunEndsBeforeTheFallbackStarts(): void
    {
        $options = Opts::of(['extensions' => ['carve.spoiler']]);
        foreach ([' ', "\t"] as $space) {
            self::assertSame([], Carve::lint(":spoiler[x[k]{$space}]\n\n[k]: /xxx\n", $options));
        }
    }

    public function testSharedLinkSeparatesFallbackTextRuns(): void
    {
        $extension = new ExtensionDefinition(
            'test.foo',
            '1',
            matcher: new Matcher(InlineExtensionForm::Inline, 'foo'),
            transform: new ClosureTransform($this->linksOnly(...)),
        );
        self::assertSame([], Carve::lint(':foo[x [y](url){#id} z]', new Options(extensions: [$extension])));
    }

    private function linksOnly(Claim $claim): InlineExtension
    {
        $fallback = $claim->fallbackInlines();
        $links = array_filter($fallback, static fn (InlineContent $node): bool => $node instanceof Link);

        return new InlineExtension(array_values($links), 'test.foo', '1', fallback: $fallback);
    }

    public function testFilteredSlotKeepsTheGapOccupiedByALink(): void
    {
        $extension = new ExtensionDefinition(
            'test.foo',
            '1',
            matcher: new Matcher(InlineExtensionForm::Inline, 'foo'),
            transform: new ClosureTransform($this->textOnly(...)),
        );
        self::assertSame([], Carve::lint(':foo[x [y](url){#id} z]', new Options(extensions: [$extension])));
    }

    private function textOnly(Claim $claim): InlineExtension
    {
        $fallback = $claim->fallbackInlines();
        $text = array_filter($fallback, static fn (InlineContent $node): bool => $node instanceof Text);
        $slots = new NodeSlots(['text' => array_values($text)]);

        return new InlineExtension([], 'test.foo', '1', fallback: $fallback, slots: $slots);
    }
}

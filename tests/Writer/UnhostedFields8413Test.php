<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Enum\Dir;
use MarkupCarve\Carve\Ast\InlineNode;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\Citation;
use MarkupCarve\Carve\Ast\Node\CitationGroup;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\CitationLocator;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Extension\FencedRender;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-117: a text and a non-breaking space lose attrs, lang and dir at the field, and nothing else changes.
 */
final class UnhostedFields8413Test extends TestCase
{
    /**
     * @param list<\MarkupCarve\Carve\Ast\InlineNode> $children
     * @param string $source
     * @param list<string> $paths
     */
    #[DataProvider('lines')]
    public function testEachFieldIsReportedAlone(array $children, string $source, array $paths): void
    {
        $expected = array_map(static fn (string $path): string => 'field-unspellable /children/0/children/' . $path, $paths);

        $this->assertSame([$source . "\n", $expected], $this->written(new Paragraph($children)));
    }

    /**
     * @return iterable<string, array{list<\MarkupCarve\Carve\Ast\InlineNode>, string, list<string>}>
     */
    public static function lines(): iterable
    {
        $attrs = new Attributes(classes: ['k']);

        yield 'before a code span' => [[new Text('a', attrs: $attrs), new Code('x')], 'a`x`', ['0/attrs']];
        yield 'before a text' => [[new Text('a', attrs: $attrs), new Text('b')], 'ab', ['0/attrs']];
        yield 'behind a text' => [[new Text('b'), new Text('a', attrs: $attrs)], 'ba', ['1/attrs']];
        yield 'in both texts' => [[new Text('a', attrs: $attrs), new Text('b', lang: 'de')], 'ab', ['0/attrs', '1/lang']];
        yield 'every field' => [[new Text('a', attrs: $attrs, dir: Dir::Rtl, lang: 'de')], 'a', ['0/attrs', '0/lang', '0/dir']];
        yield 'spaces that end the line' => [[new Text('a'), new Text(' ', attrs: $attrs)], 'a', ['1/attrs']];
        yield 'an empty text' => [[new Text('a'), new Text('', lang: 'de')], 'a', ['1/lang']];
        yield 'a non-breaking space' => [
            [new Text('a'), new NonBreakingSpace(attrs: $attrs, dir: Dir::Rtl), new Text('b')],
            'a\\ b',
            ['1/attrs', '1/dir'],
        ];
    }

    public function testEveryInlineSlot(): void
    {
        $heading = new Heading([new Text('a', lang: 'de')], 2);
        $link = new Paragraph([new Link([new Text('a', dir: Dir::Rtl)], href: 'u')]);

        $this->assertSame(['field-unspellable /children/0/children/0/lang'], $this->written($heading)[1]);
        $this->assertSame(['field-unspellable /children/0/children/0/children/0/dir'], $this->written($link)[1]);
    }

    public function testTheSourceIsThatOfTheTreeWithoutTheFields(): void
    {
        $siblings = [new Code('c'), new Text('z'), new Strong([new Text('s')]), new SoftBreak()];
        foreach (['a', ' ', 'a ', '*b*', '', '[x]', "a\n\nb", '\\', '{.c}', '| x'] as $value) {
            foreach ($siblings as $next) {
                $around = static fn (InlineNode $node): Paragraph => new Paragraph([new Text('x '), $node, $next, new Text('end')]);
                [$source, $losses] = $this->written($around(new Text($value, lang: 'de')));
                [$plain, $others] = $this->written($around(new Text($value)));
                $this->assertSame($plain, $source);
                // The language parts the blank from the text before it, whose own blank is then lost (carve#8461).
                $parted = $value === ' ' && $next instanceof SoftBreak ? ['field-unspellable /children/0/children/0/value'] : [];
                $expected = [...$parted, 'field-unspellable /children/0/children/1/lang'];
                $this->assertSame($expected, array_values(array_diff($losses, $others)));
                $this->assertCount(count($others) + count($expected), $losses);
            }
        }
    }

    public function testAnEmptyTextInAPairIsWritten(): void
    {
        $pair = new Strong([new Text(''), new Text('a')]);

        $this->assertSame("[y]*a*\n", $this->written(new Paragraph([new Text('[y]'), $pair]))[0]);
    }

    public function testTheCaptionOfAClaimedCodeBlock(): void
    {
        $source = "```mermaid\na\n```\n^ Cap\n";
        $options = new Options(extensions: [FencedRender::mermaid()]);
        $tree = Carve::parse($source, $options);
        $claim = $tree->children[0];
        $this->assertObjectHasProperty('fallback', $claim);
        $fence = $claim->fallback[0];
        $this->assertInstanceOf(CodeBlock::class, $fence);
        $caption = new Caption([new Paragraph([new Text('Cap', lang: 'de')])]);
        $changed = $tree->withChildren([$claim->withFallback([$fence->withCaption($caption)])]);
        foreach ([null, $options] as $options) {
            $written = Carve::writeWithDiagnostics($changed, $options);
            $this->assertSame($source, $written->source);
            $this->assertSame(
                ['field-unspellable /children/0/fallback/0/caption/children/0/children/0/lang'],
                array_map($this->entry(...), $written->diagnostics),
            );
        }
    }

    public function testTextInACitationLocatorLosesItsFields(): void
    {
        $locator = new CitationLocator([new Text('4', lang: 'de')], 'page');
        $group = new CitationGroup([new Citation('doe', 'citation', locator: $locator)], '[@doe, p. 4]');
        $this->assertSame(
            [
                "[@doe, p. 4]\n",
                [
                    'structure-unspellable /children/0/children/0',
                    'field-unspellable /children/0/children/0/children/0/locator/children/0/lang',
                ],
            ],
            $this->written(new Paragraph([$group])),
        );
    }

    /**
     * @return array{string, list<string>}
     */
    private function written(Heading|Paragraph $block): array
    {
        $written = Carve::writeWithDiagnostics(new Document([$block], '3.0'));

        return [$written->source, array_values(array_map($this->entry(...), $written->diagnostics))];
    }

    private function entry(Diagnostic $entry): string
    {
        return $entry->code->value . ' ' . $entry->path;
    }
}

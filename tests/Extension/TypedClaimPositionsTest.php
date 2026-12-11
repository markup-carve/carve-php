<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\RenderHost;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Test\Support\EngineOracleFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6868: the typed render hands a claim transform the claimed node with the positions `Engine` gives it
 * (C2-X-005, C2-A-138).
 */
final class TypedClaimPositionsTest extends TestCase
{
    /**
     * @var list<list<string>>
     */
    private array $seen = [];

    /**
     * @return array<string, array{string}>
     */
    public static function shapes(): array
    {
        return [
            'div' => ["Intro.\n\n::: item\nx *y*\n:::\n"],
            'div in a quote' => ["> ::: item\n> - a\n> - b `c`\n> :::\n"],
            'nested div' => ["::: item\n::: other\ninner\n:::\n:::\n"],
            'titled div' => ["::: item \"T *t*\"\nbody\n:::\n"],
            'fence' => ["``` fig \"Title\"\nbody\n```\n"],
            'inline' => ["A :p[x *y*] b.\n"],
            'inline in a list' => ["- Ünï :p[äö]{.c}\n"],
            'leaf' => ["::lf[label *e*]\n"],
        ];
    }

    #[DataProvider('shapes')]
    public function testATransformReadsThePositionsOfTheEngine(string $source): void
    {
        $options = new Options(extensions: $this->definitions());
        $this->seen = [];
        $recorded = EngineOracleFixture::load('TypedClaimPositionsTest/renders')[$source];
        $engine = $recorded['html'];
        $expected = $recorded['seen'];

        self::assertSame($engine, Carve::render($source, $options));
        self::assertSame($expected, $this->taken());
        self::assertNotSame([], $expected);
        self::assertStringNotContainsString(':-', implode(' ', array_merge(...$expected)));
    }

    /**
     * @return list<\MarkupCarve\Carve\Extension\ExtensionDefinition>
     */
    private function definitions(): array
    {
        $block = fn (string $name) => function (Claim $claim) use ($name): BlockExtension {
            $this->seen[] = $this->positions($claim);

            return new BlockExtension(children: [new Paragraph([new Text('b')])], name: $name, version: '1', fallback: []);
        };
        $renderer = static fn (BlockExtension|InlineExtension $node, RenderHost $host): OutputNode => new Element('x');

        return [
            new ExtensionDefinition(
                'm.item',
                '1',
                matcher: new Matcher(BlockExtensionForm::Div, 'item'),
                transform: $block('m.item'),
                renderer: $renderer,
            ),
            new ExtensionDefinition(
                'm.fig',
                '1',
                matcher: new Matcher(BlockExtensionForm::Fence, 'fig'),
                transform: $block('m.fig'),
                renderer: $renderer,
            ),
            new ExtensionDefinition(
                'm.leaf',
                '1',
                matcher: new Matcher(BlockExtensionForm::Leaf, 'lf'),
                transform: $block('m.leaf'),
                renderer: $renderer,
            ),
            new ExtensionDefinition(
                'm.p',
                '1',
                matcher: new Matcher(InlineExtensionForm::Inline, 'p'),
                transform: function (Claim $claim): InlineExtension {
                    $this->seen[] = $this->positions($claim);

                    return new InlineExtension(children: [], name: 'm.p', version: '1', fallback: $claim->fallbackInlines());
                },
                renderer: $renderer,
            ),
        ];
    }

    /**
     * The positions the transforms read since the last call.
     *
     * @return list<list<string>>
     */
    private function taken(): array
    {
        $seen = $this->seen;
        $this->seen = [];

        return $seen;
    }

    /**
     * @return list<string>
     */
    private function positions(Claim $claim): array
    {
        $out = [];
        foreach ((new NodeWalker($claim->typedNode()))->walk() as $node) {
            $pos = $node->pos ?? null;
            $out[] = $node->type()->value . ($pos === null ? ':-' : ':' . $pos->startOffset . '-' . $pos->endOffset
                . '@' . $pos->startLine . '.' . $pos->startColumn . '-' . $pos->endLine . '.' . $pos->endColumn);
        }

        return $out;
    }
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use InvalidArgumentException;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Spoiler;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-X-015, C2-X-022: a transform whose fallback still holds an extension node after its unqualified inline extensions
 * are lowered to spans is refused and the core node stays, as in carve-js.
 */
final class RefusedTransformTest extends TestCase
{
    public function testNestedSpoilerClaimsBothAndLowersTheInnerInTheFallback(): void
    {
        $json = Carve::encodeTree(Carve::parse("A :spoiler[nested :spoiler[in]] word.\n", Opts::of(['extensions' => [Spoiler::bundle()]])));
        $tree = self::withoutPositions(json_decode($json, true, 512, JSON_THROW_ON_ERROR));
        self::assertIsArray($tree);
        $blocks = $tree['children'];
        self::assertIsArray($blocks);
        self::assertIsArray($blocks[0]);

        self::assertSame(
            [
                ['type' => 'text', 'value' => 'A '],
                [
                    'children' => [
                        ['type' => 'text', 'value' => 'nested '],
                        [
                            'children' => [['type' => 'text', 'value' => 'in']],
                            'fallback' => [['type' => 'text', 'value' => 'in']],
                            'name' => 'carve.spoiler',
                            'source' => ['body' => 'in', 'form' => 'inline', 'name' => 'spoiler'],
                            'type' => 'inline_extension',
                            'version' => '1',
                        ],
                    ],
                    'fallback' => [
                        ['type' => 'text', 'value' => 'nested '],
                        ['attrs' => ['classes' => ['ext-spoiler']], 'children' => [['type' => 'text', 'value' => 'in']], 'type' => 'span'],
                    ],
                    'name' => 'carve.spoiler',
                    'source' => ['body' => 'nested :spoiler[in]', 'form' => 'inline', 'name' => 'spoiler'],
                    'type' => 'inline_extension',
                    'version' => '1',
                ],
                ['type' => 'text', 'value' => ' word.'],
            ],
            $blocks[0]['children'] ?? null,
        );
    }

    public function testQualifiedNodeInTheFallbackIsRefusedWhenTheTransformBuildsIt(): void
    {
        $inner = new InlineExtension([], 'shop.inner', '1', fallback: [new Text('y')]);

        $this->expectException(InvalidArgumentException::class);
        new InlineExtension([], 'shop.product', '1', fallback: [new Text('x '), $inner]);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function documents(): array
    {
        return [
            'paragraph' => [
                "A :spoiler[nested :spoiler[in]] word.\n",
                '<p>A <span class="spoiler">nested <span class="spoiler">in</span></span> word.</p>',
            ],
            'depth three with attributes' => [
                "A :spoiler[a :spoiler[b :spoiler[c]{.x}]] d.\n",
                '<p>A <span class="spoiler">a <span class="spoiler">b <span class="spoiler x">c</span></span></span> d.</p>',
            ],
            'list item' => [
                "- A :spoiler[nested :spoiler[in]] word.\n",
                "<ul>\n  <li>A <span class=\"spoiler\">nested <span class=\"spoiler\">in</span></span> word.</li>\n</ul>",
            ],
            'emphasis' => [
                "A *x :spoiler[nested :spoiler[in]] y*.\n",
                '<p>A <strong>x <span class="spoiler">nested <span class="spoiler">in</span></span> y</strong>.</p>',
            ],
        ];
    }

    #[DataProvider('documents')]
    public function testTreeReadsBack(string $source, string $html): void
    {
        $options = ['extensions' => [Spoiler::bundle()]];
        $read = Carve::decodeTree(Carve::encodeTree(Carve::parse($source, Opts::of($options))), ...Opts::tree($options));

        self::assertSame($html, trim(Carve::render($source, ...Opts::render($options))));
        self::assertSame($html, trim(Carve::render(Opts::doc($read), ...Opts::render($options))));
        self::assertSame($source, Carve::write(Opts::doc($read)));
    }

    private static function withoutPositions(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        unset($value['pos']);

        return array_map(self::withoutPositions(...), $value);
    }
}

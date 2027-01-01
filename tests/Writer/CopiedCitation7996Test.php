<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\UnusedExtensionList;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-117: beside a loss, a citation group keeps the `raw` that the tree holds.
 */
final class CopiedCitation7996Test extends TestCase
{
    /**
     * @var string
     */
    private const RAW = '[@k, [OK](ka)]';

    /**
     * @param array<array<string, mixed>> $nodes
     * @param string $source
     * @param array<string> $losses
     */
    #[DataProvider('trees')]
    public function testTheCitationTakesNoBackslash(array $nodes, string $source, array $losses): void
    {
        $written = Carve::writeWithDiagnostics(Carve::decodeTree((string)json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'extensions' => [['name' => 'a.b', 'version' => '1', 'required' => false, 'slots' => []]],
            'children' => $nodes,
        ])));

        $this->assertSame($source, $written->source);
        $list = UnusedExtensionList::losses((string)json_encode($nodes), name: 'a.b');
        $this->assertSame([...$list, ...$losses], array_column($written->diagnostics, 'path'));
    }

    /**
     * @return iterable<string, array{array<array<string, mixed>>, string, array<string>}>
     */
    public static function trees(): iterable
    {
        $text = self::text("a\n\nb [OK](ka) ");
        $split = self::text("a\n\nb ");
        $tail = self::text(' z');
        $loss = '/children/0/children/0/value';
        $second = '/children/0/children/1';
        $third = '/children/0/children/2';

        yield 'citation behind the link' => [
            [self::paragraph($text, self::link(), self::citation(), $tail)],
            "a\n\nb \\[OK](ka) [OK](ka)[@k, [OK](ka)] z\n",
            [$loss, $third],
        ];

        yield 'citation before the link' => [
            [self::paragraph($text, self::citation(), self::text(' '), self::link(), $tail)],
            "a\n\nb \\[OK](ka) [@k, [OK](ka)] [OK](ka) z\n",
            [$loss, $second],
        ];

        yield 'citation without the link beside it' => [
            [self::paragraph($text, self::citation(), $tail)],
            "a\n\nb \\[OK](ka) [@k, [OK](ka)] z\n",
            [$loss, $second],
        ];

        yield 'text behind the citation' => [
            [self::paragraph($split, self::link(), self::citation(), self::text(' [OK](ka) z'))],
            "a\n\nb [OK](ka)[@k, [OK](ka)] \\[OK](ka) z\n",
            [$loss, $third],
        ];

        yield 'two equal citations' => [
            [self::paragraph($text, self::link(), self::citation(), self::text(' y '), self::citation(), $tail)],
            "a\n\nb \\[OK](ka) [OK](ka)[@k, [OK](ka)] y [@k, [OK](ka)] z\n",
            [$loss, $third, '/children/0/children/4'],
        ];

        yield 'two citations side by side' => [
            [self::paragraph($text, self::link(), self::citation(), self::citation('[@m, [OK](ka)]'), $tail)],
            "a\n\nb \\[OK](ka) [OK](ka)[@k, [OK](ka)][@m, [OK](ka)] z\n",
            [$loss, $third, '/children/0/children/3'],
        ];

        yield 'citation that holds another one' => [
            [self::paragraph($text, self::citation('[@m, [@k, [OK](ka)]]'), self::text(' '), self::citation(), $tail)],
            "a\n\nb \\[OK](ka) [@m, [@k, [OK](ka)]] [@k, [OK](ka)] z\n",
            [$loss, $second, '/children/0/children/3'],
        ];

        yield 'citation without a link' => [
            [self::paragraph($text, self::link(), self::citation('[@k, p. 3]'), $tail)],
            "a\n\nb \\[OK](ka) [OK](ka)[@k, p. 3] z\n",
            [$loss, $third],
        ];

        yield 'citation with an attribute block' => [
            [self::paragraph($text, self::link(), self::citation('[@k, [OK](ka)]{.c}'), $tail)],
            "a\n\nb \\[OK](ka) [OK](ka)[@k, [OK](ka)]{.c} z\n",
            [$loss, $third],
        ];

        yield 'citation over two lines of a quote' => [
            [
                [
                    'type' => 'block_quote',
                    'children' => [self::paragraph($text, self::link(), self::citation("[@k,\n[OK](ka)]"), $tail)],
                ],
            ],
            "> a\n>\n> b \\[OK](ka) [OK](ka)[@k,\n> [OK](ka)] z\n",
            ['/children/0/children/0/children/0/value', '/children/0/children/0/children/2'],
        ];

        yield 'text with the letters behind the link of the citation' => [
            [
                self::paragraph(
                    self::text("a\n\nb [OK](ka) abcdefgh "),
                    self::citation('[@k, [OK](ka) abcdefgh]'),
                    self::text(' '),
                    self::link(),
                    $tail,
                ),
            ],
            "a\n\nb \\[OK](ka) abcdefgh [@k, [OK](ka) abcdefgh] [OK](ka) z\n",
            [$loss, $second],
        ];

        // C2-W-117: the copied raw stays as the tree holds it, so the backslash goes in front of it.
        yield 'link of the tree right behind the citation, which only a backslash keeps' => [
            [self::paragraph($text, self::citation(), self::link(), $tail)],
            "a\n\nb \\[OK](ka) \\[@k, [OK](ka)][OK](ka) z\n",
            [$loss, $second],
        ];

        yield 'text in brackets between the citation and another one before the link' => [
            [self::paragraph($split, self::citation(), self::text('[x]'), self::citation('[@m]'), self::link())],
            "a\n\nb [@k, [OK](ka)]\\[x]\\[@m][OK](ka)\n",
            [$loss, $second, '/children/0/children/3'],
        ];

        yield 'texts around the citation that would take in the link' => [
            [self::paragraph(self::text('[ [y](kb) '), self::citation(), self::text(' ^[n]'), self::link(), $tail)],
            "[ [y\\](kb) [@k, [OK](ka)] \\^[n\\][OK](ka) z\n",
            [$second],
        ];

        $reference = ['type' => 'link', 'key' => 'q', 'namespace' => 'link', 'refForm' => 'full', 'children' => [self::text('OK')]];

        $taking = self::paragraph(self::text('[ [y](kb) '), self::citation(), self::text(' ^[n]'), self::link(), $tail);
        $taken = '[ [y\\](kb) [@k, [OK](ka)] \\^[n\\][OK](ka) z';
        $other = ['type' => 'link', 'key' => 'OK', 'namespace' => 'link', 'refForm' => 'full', 'children' => [self::text('other')]];

        yield 'texts that would take in the link as a reference with a target' => [
            [$taking, ['type' => 'link_reference_definition', 'key' => 'OK', 'href' => 'u', 'namespace' => 'link']],
            $taken . "\n\n[OK]: u\n",
            [$second],
        ];

        yield 'texts that would take in the link, with a reference of the same key elsewhere' => [
            [$taking, self::paragraph($other)],
            $taken . "\n\n[other][OK]\n",
            [$second],
        ];

        yield 'reference of the tree with a target that is lost' => [
            [self::paragraph(self::citation(), self::text(' '), ['href' => 'a'] + $reference, self::text('(ka)'))],
            "[@k, [OK](ka)] [OK][q](ka)\n",
            ['/children/0/children/0', '/children/0/children/2/href'],
        ];

        yield 'reference of the tree with two spaces in its key' => [
            [self::paragraph(self::citation(), self::text(' '), ['key' => 'x  y'] + $reference, self::text('(ka)'))],
            "[@k, [OK](ka)] [OK][x  y](ka)\n",
            ['/children/0/children/0'],
        ];

        yield 'reference of the tree before a parenthesis' => [
            [self::paragraph(self::citation(), self::text(' '), $reference, self::text('(ka)'))],
            "[@k, [OK](ka)] [OK][q](ka)\n",
            ['/children/0/children/0'],
        ];

        yield 'texts with a link beside a citation, without a report of their own' => [
            [
                self::paragraph(
                    self::text(self::RAW),
                    ['type' => 'link', 'href' => 'kb', 'children' => [self::text('OK')]],
                    self::text(' [OK](ka) '),
                    self::citation('[@k, p. 3]'),
                    self::text(self::RAW),
                ),
            ],
            "\\[\\@k, \\[OK](ka)][OK](kb) \\[OK](ka) \\[@k, p. 3]\\[\\@k, \\[OK](ka)]\n",
            ['/children/0/children/3'],
        ];

        yield 'citation with an escaped closing bracket' => [
            [self::paragraph(self::citation('[@m, a \\] [OK](ka)]'), self::text(" a\n\nb [OK](ka) "))],
            "[@m, a \\] [OK](ka)] a\n\nb \\[OK](ka)\n",
            ['/children/0/children/0', '/children/0/children/1/value'],
        ];

        yield 'citation with an escaped opening bracket' => [
            [self::paragraph(self::citation('[@m, a \\[ [OK](ka)]'), self::text(" a\n\nb [OK](ka) "))],
            "[@m, a \\[ [OK](ka)] a\n\nb \\[OK](ka)\n",
            ['/children/0/children/0', '/children/0/children/1/value'],
        ];

        yield 'citation in front of a text that takes the escape for its bracket' => [
            [
                self::paragraph(self::text(' [@k, [OK](ka)]'), self::link(), self::text('<b>')),
                self::paragraph(self::citation('[@k, [OK](ka) abcdefgh]'), self::text('{.x}z')),
            ],
            " [\\@k, [OK\\](ka)\\][OK](ka)\\<b>\n\n\\[@k, [OK](ka) abcdefgh]\\{.x}z\n",
            [$loss, '/children/1/children/0'],
        ];

        yield 'citation beside a copied extension with the same one' => [
            [
                self::paragraph(
                    $text,
                    self::citation(),
                    self::text(' '),
                    [
                        'type' => 'inline_extension',
                        'name' => 'a.b',
                        'version' => '1',
                        'children' => [],
                        'fallback' => [self::text('q')],
                        'source' => ['form' => 'inline', 'name' => 'wiki', 'body' => self::RAW],
                    ],
                    $tail,
                ),
            ],
            "a\n\nb \\[OK](ka) [@k, [OK](ka)] :wiki[[@k, [OK](ka)]] z\n",
            [$loss, $second],
        ];
    }

    /**
     * @param array<string, mixed> ...$children
     *
     * @return array<string, mixed>
     */
    private static function paragraph(array ...$children): array
    {
        return ['type' => 'paragraph', 'children' => $children];
    }

    /**
     * @return array<string, mixed>
     */
    private static function citation(string $raw = self::RAW): array
    {
        return [
            'type' => 'citation_group',
            'raw' => $raw,
            'children' => [['type' => 'citation', 'key' => 'j', 'namespace' => 'citation']],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function link(): array
    {
        return ['type' => 'link', 'href' => 'ka', 'children' => [self::text('OK')]];
    }

    /**
     * @return array<string, mixed>
     */
    private static function text(string $value): array
    {
        return ['type' => 'text', 'value' => $value];
    }
}

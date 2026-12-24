<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WeakReference;

/**
 * C2-N-054, C2-H-141: a reference takes the attributes of the definition that gives it its destination
 * (markup-carve/carve 8748).
 */
final class IncludedDefinitionAttributes8748Test extends TestCase
{
    /**
     * @param string $source
     * @param array<string, string> $files
     * @param string $expected
     */
    #[DataProvider('documents')]
    public function testTheAttributesComeFromTheDefinitionOfTheFile(string $source, array $files, string $expected): void
    {
        self::assertSame($expected, Carve::render($source, $this->options($files)));

        $tree = Carve::decodeTree(Carve::encodeTree(Carve::parse($source, $this->options($files))));
        self::assertSame($expected, Carve::render($tree, $this->options($files)));
    }

    /**
     * @return iterable<string, array{string, array<string, string>, string}>
     */
    public static function documents(): iterable
    {
        $root = "[r]: /root {title=root}\n\n{{ c }}\n";
        $child = "\n\n[r]: /child {title=child}\n";
        $link = '<a href="/child" title="child">a</a>';

        yield 'a link' => [$root, ['c' => '[a][r]' . $child], '<p>' . $link . '</p>'];
        yield 'an image' => [$root, ['c' => '![a][r]' . $child], '<img src="/child" alt="a" title="child">'];
        yield 'an image with attributes on its paragraph' => [
            $root,
            ['c' => "{.x}\n![a][r]" . $child],
            '<img src="/child" alt="a" class="x" title="child">',
        ];

        yield 'a class and a language' => [
            $root,
            ['c' => "[a][r]\n\n[r]: /child {.c :de}\n"],
            '<p><a href="/child" class="c" lang="de">a</a></p>',
        ];

        yield 'a definition without attributes' => [$root, ['c' => "[a][r]\n\n[r]: /child\n"], '<p><a href="/child">a</a></p>'];
        yield 'a key that only the child defines' => ["{{ c }}\n", ['c' => '[a][r]' . $child], '<p>' . $link . '</p>'];
        yield 'a definition around the child' => [$root, ['c' => '[a][r]'], '<p><a href="/root" title="root">a</a></p>'];
        yield 'a definition of the file between' => [$root, ['c' => '{{ d }}' . $child, 'd' => '[a][r]'], '<p>' . $link . '</p>'];
        yield 'a snippet copied out of the child' => [
            $root . "\n" . '{{ $s }}' . "\n",
            ['c' => '{$s}: [a][r]' . $child],
            '<p>' . $link . '</p>',
        ];
    }

    /**
     * The blocks of a long description may hold an include too.
     */
    public function testAnIncludeInsideALongDescription(): void
    {
        $child = Carve::parse("[a][r]\n\n[r]: /child {title=child}\n");
        $root = Carve::parse("[r]: /root {title=root}\n");
        $image = new Image(src: '/i', alt: 'x', longDescription: [new IncludeNode('c', file: 'c', children: $child->children)]);
        $html = Carve::render($root->withChildren([...$root->children, new Paragraph([$image])]));

        self::assertStringContainsString('<a href="/child" title="child">a</a>', $html);
    }

    public function testARenderDoesNotKeepItsDocument(): void
    {
        $collects = gc_enabled();
        gc_disable();
        $document = Carve::parse("[a][r]\n\n[r]: /u\n");
        Carve::render($document);
        $held = WeakReference::create($document);
        unset($document);
        $kept = $held->get() !== null;
        if ($collects) {
            gc_enable();
        }

        self::assertFalse($kept);
    }

    public function testTheRoundtripCarrierHoldsTheSameDefinition(): void
    {
        self::assertSame(
            '<p><a href="/child" data-carve-ref="r" data-carve-ref-attrs="{title=child}" title="child">a</a></p>',
            Carve::render(
                "[r]: /root {title=root}\n\n{{ c }}\n",
                $this->options(['c' => "[a][r]\n\n[r]: /child {title=child}\n"], ['roundtrip' => true]),
            ),
        );
    }

    /**
     * @param array<string, string> $files
     * @param array<string, bool> $more
     */
    private function options(array $files, array $more = []): Options
    {
        return Opts::of($more + [

            'includes' => [
                'resolver' => static fn (array $request): array => isset($files[$request['path']])
                ? ['text' => $files[$request['path']], 'id' => $request['path']] : ['error' => 'not-found'],
            ],
        ]);
    }
}

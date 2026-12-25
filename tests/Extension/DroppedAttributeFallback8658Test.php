<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-X-035, C2-H-017: an attribute that the renderer drops keeps the element (markup-carve/carve 8658).
 */
final class DroppedAttributeFallback8658Test extends TestCase
{
    /**
     * @return array<string, array{array<string, mixed>, string|null}>
     */
    public static function fields(): array
    {
        return [
            'event handler' => [['attrs' => ['keyValues' => [['onclick', 'x']]]], ''],
            'denied name' => [['attrs' => ['keyValues' => [['formaction', '/x']]]], ''],
            'reserved name' => [['attrs' => ['keyValues' => [['data-marker', 'x']]]], ''],
            'blanked value' => [['attrs' => ['keyValues' => [['title', 'shell: x']]]], ' title=""'],
            'class beside it' => [['attrs' => ['classes' => ['k'], 'keyValues' => [['onclick', 'x']]]], ' class="k"'],
            'language' => [['lang' => 'de'], ' lang="de"'],
            'none' => [[], null],
        ];
    }

    /**
     * @param array<string, mixed> $fields
     * @param string|null $tag
     */
    #[DataProvider('fields')]
    public function testANodeWithoutARenderer(array $fields, ?string $tag): void
    {
        $node = ['name' => 'acme.box', 'version' => '1', 'children' => []] + $fields;
        $block = ['type' => 'block_extension', 'fallback' => [self::paragraph(['type' => 'text', 'value' => 'd'])]] + $node;
        $inline = ['type' => 'inline_extension', 'fallback' => [['type' => 'text', 'value' => 'i']]] + $node;

        self::assertSame($tag === null ? '<p>d</p>' : "<div{$tag}>\n  <p>d</p>\n</div>", self::rendered($block));
        self::assertSame($tag === null ? '<p>i</p>' : "<p><span{$tag}>i</span></p>", self::rendered(self::paragraph($inline)));
    }

    public function testAFallbackThatARendererChooses(): void
    {
        foreach (['onclick=x', 'data-marker=x'] as $attribute) {
            $html = Carve::render(':wiki[|x]{' . $attribute . '}', Opts::of(['extensions' => ['carve.wiki']]));
            self::assertSame('<p><span>x</span></p>', $html);
        }
    }

    /**
     * C2-N-092: a copy drops its id, so it carries nothing.
     */
    public function testACopyWithOnlyAnId(): void
    {
        $html = Carve::render('{$s}: :wiki[|x]{#a}' . "\n\n" . '{{ $s }}' . "\n", Opts::of(['extensions' => ['carve.wiki']]));
        self::assertSame('<p>x</p>', $html);
    }

    /**
     * @param array<string, mixed> $child
     *
     * @return array<string, mixed>
     */
    private static function paragraph(array $child): array
    {
        return ['type' => 'paragraph', 'children' => [$child]];
    }

    /**
     * @param array<string, mixed> $node
     */
    private static function rendered(array $node): string
    {
        $extensions = [['name' => 'acme.box', 'version' => '1', 'required' => false, 'slots' => []]];
        $tree = ['type' => 'document', 'astVersion' => '3.0', 'extensions' => $extensions, 'children' => [$node]];

        return Carve::render(Carve::decodeTree(json_encode($tree, JSON_THROW_ON_ERROR)));
    }
}

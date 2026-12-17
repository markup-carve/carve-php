<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\ProseMirror;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\ProseMirror\ProseMirrorRenderer;
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DestinationWhitespaceTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function destinations(): array
    {
        return [
            'space' => ['/o b', '/o%20b'],
            'tab' => ["/o\tb", '/o%09b'],
            'line feed' => ["/o\nb", '/o%0Ab'],
            'CRLF' => ["/o\r\nb", '/o%0D%0Ab'],
            'edges' => [" \n/a\t ", '/a'],
            'an encoded space at the end stays' => ['/a b%20', '/a%20b%20'],
            'encoded already' => ['/o%20b', '/o%20b'],
            'no-break space' => ["/o\u{a0}b", "/o\u{a0}b"],
            'lone CR' => ["/o\rb", "/o\rb"],
            'only a space' => [' ', ''],
        ];
    }

    #[DataProvider('destinations')]
    public function testLink(string $given, string $saved): void
    {
        $mark = ['type' => 'link', 'attrs' => ['href' => $given]];

        $this->assertSaves('[t](' . $saved . ")\n", ['type' => 'text', 'text' => 't', 'marks' => [$mark]]);
    }

    #[DataProvider('destinations')]
    public function testImage(string $given, string $saved): void
    {
        $this->assertSaves('![x](' . $saved . ")\n", ['type' => 'image', 'attrs' => ['src' => $given, 'alt' => 'x']]);
    }

    public function testAParsedAddressIsSavedAsLoaded(): void
    {
        foreach (["[t](/a\rb)\n", "[t][r]\n\n[r]: /a\rb\n", "{id=\"a b\"}\n= Head\n\n[Head][] and [t][Head]\n"] as $source) {
            $doc = (new ProseMirrorRenderer())->render(Carve::parse($source));

            $this->assertSame($source, (new ProseMirrorToCarve())->convert($doc));
        }
    }

    public function testTwoSpellingsOfOneAddressAreOneLink(): void
    {
        $text = static fn (string $text, string $href): array => [

            'type' => 'text',
            'text' => $text,
            'marks' => [
                ['type' => 'link', 'attrs' => ['href' => $href, 'carve' => ['$id' => 1, '$depth' => 0]]],
            ],
        ];

        $this->assertSaves("[ab](my%20page)\n", $text('a', 'my%20page'), $text('b', 'my page'));
    }

    public function testAReferenceWithoutItsDefinitionHasAnAddressOfItsOwn(): void
    {
        $carve = ['key' => 'r', 'namespace' => 'link', 'refForm' => 'full', '$id' => 1, '$depth' => 0, '$defined' => true];
        $mark = ['type' => 'link', 'attrs' => ['href' => '/new path', 'carve' => $carve]];

        $this->assertSaves("[t](/new%20path)\n", ['type' => 'text', 'text' => 't', 'marks' => [$mark]]);
    }

    /**
     * @param string $expected
     * @param array<string, mixed> $inline
     */
    private function assertSaves(string $expected, array ...$inline): void
    {
        $doc = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => $inline]]];
        $result = (new ProseMirrorToCarve())->convertWithDiagnostics($doc);

        $this->assertSame($expected, (new ProseMirrorToCarve())->convert($doc));
        $this->assertSame($expected, $result->source);
        $this->assertSame([], $result->codes());
    }
}

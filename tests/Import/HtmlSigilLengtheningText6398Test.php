<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6398: a tag or mention name that the following text lengthens (C2-I-092) also takes that text's value,
 * so both fields are reported (C2-W-117), in path order (C2-W-158).
 */
final class HtmlSigilLengtheningText6398Test extends TestCase
{
    public function testHtmlImport(): void
    {
        $result = Carve::importDocument("<p>{<span class=\"tag\"><strong>#ins</strong></span>ztall .featured}\n## Setup</p>");

        self::assertSame("\\{#insztall .featured}\n## Setup\n", $result->source);
        self::assertSame(['field-unspellable', 'field-unspellable'], $result->codes());
        self::assertSame(
            ['/children/0/children/1/name', '/children/0/children/2/value'],
            array_map(static fn ($d): string => (string)$d->path, $result->diagnostics),
        );
    }

    /**
     * @return array<string, array{array<mixed>, string, array<string>}>
     */
    public static function cases(): array
    {
        $text = static fn (string $value): array => ['type' => 'text', 'value' => $value];

        return [
            'tag' => [[$text('a '), ['type' => 'tag', 'name' => 'ins'], $text('z b')], "a #insz b\n", ['/1/name', '/2/value']],
            'mention' => [
                [$text('a '), ['type' => 'mention', 'kind' => 'user', 'target' => 'q'], $text('1 b')],
                "a @q1 b\n",
                ['/1/target', '/2/value'],
            ],
            'tag first' => [[['type' => 'tag', 'name' => 'x-y'], $text('z}')], "#x-yz}\n", ['/0/name', '/1/value']],
            'double dot ends the name' => [
                [$text('a '), ['type' => 'tag', 'name' => 'ins'], $text('z..q')],
                "a #insz..q\n",
                ['/1/name', '/2/value'],
            ],
            'taken whole' => [[['type' => 'tag', 'name' => 'a.b'], $text('x.y')], "#a.bx.y\n", ['/0/name']],
            'escaped hyphen keeps the text' => [[['type' => 'tag', 'name' => 'a.b'], $text('-y')], "#a.b\\-y\n", []],
            'space keeps the text' => [[$text('a '), ['type' => 'tag', 'name' => 'ins'], $text(' b')], "a #ins b\n", []],
        ];
    }

    /**
     * @param array<mixed> $inlines
     * @param string $source
     * @param array<string> $paths Below the paragraph.
     */
    #[DataProvider('cases')]
    public function testWriter(array $inlines, string $source, array $paths): void
    {
        $result = Carve::writeWithDiagnostics(Opts::doc([
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [['type' => 'paragraph', 'children' => $inlines]],
        ]));

        self::assertSame($source, $result->source);
        self::assertSame(
            array_map(static fn (string $path): string => '/children/0/children' . $path, $paths),
            array_map(static fn ($d): string => (string)$d->path, $result->diagnostics),
        );
    }
}

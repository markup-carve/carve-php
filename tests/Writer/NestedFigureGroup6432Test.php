<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Cli\Command;
use MarkupCarve\Carve\Cli\ImportCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NestedFigureGroup6432Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function htmlCases(): iterable
    {
        yield 'direct' => [
            '<figure><figure><p>x</p><figcaption>Inner</figcaption></figure><figcaption>Outer</figcaption></figure>',
            '/children/0/children/0',
        ];

        yield 'through a container' => [
            '<figure class="carve-figure-group"><div><figure><p>x</p><figcaption>Inner</figcaption></figure></div></figure>',
            '/children/0/children/0/children/0',
        ];
    }

    #[DataProvider('htmlCases')]
    public function testHtmlImportReportsTheInnerGroup(string $html, string $path): void
    {
        $result = Carve::importHtml($html);
        self::assertContains(['structure-unspellable', $path], self::losses($result->diagnostics));
        [$status, $out, $err] = self::call(['import', '--from', 'html', '-'], $html);
        self::assertSame(1, $status);
        self::assertSame('', $out);
        self::assertStringContainsString('structure-unspellable at ' . $path, $err);
    }

    public function testFmtFromAstReportsTheInnerGroupAndRefuses(): void
    {
        $paragraph = static fn (string $text): array => [
            'type' => 'paragraph',
            'children' => [['type' => 'text', 'value' => $text]],
        ];
        $caption = static fn (string $text): array => [
            'type' => 'caption',
            'children' => [$paragraph($text)],
        ];
        $tree = [
            'type' => 'document',
            'astVersion' => '2.0',
            'children' => [
                [
                    'type' => 'figure_group',
                    'children' => [
                        [
                            'type' => 'figure_group',
                            'children' => [$paragraph('x')],
                            'caption' => $caption('Inner'),
                        ],
                    ],
                    'caption' => $caption('Outer'),
                ],
            ],
        ];
        $result = Carve::writeWithDiagnostics($tree);
        self::assertSame([['structure-unspellable', '/children/0/children/0']], self::losses($result->diagnostics));
        [$status, $out, $err] = self::call(['fmt', '--from-ast', '-'], (string)json_encode($tree));
        self::assertSame(1, $status);
        self::assertSame('', $out);
        self::assertSame(
            "carve[writer-refused]: structure-unspellable: Carve source cannot spell a figure_group node here at /children/0/children/0\n",
            $err,
        );
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return array<array{string, string}>
     */
    private static function losses(array $diagnostics): array
    {
        return array_map(static fn ($d): array => [$d->code, (string)$d->path], array_values(array_filter(
            $diagnostics,
            static fn ($d): bool => str_ends_with($d->code, '-unspellable'),
        )));
    }

    /**
     * @param array<string> $args
     * @param string $input
     *
     * @return array{int, string, string}
     */
    private static function call(array $args, string $input): array
    {
        $in = fopen('php://memory', 'r+');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        self::assertNotFalse($in);
        self::assertNotFalse($out);
        self::assertNotFalse($err);
        fwrite($in, $input);
        rewind($in);
        $status = $args[0] === 'import'
            ? ImportCommand::main(array_slice($args, 1), $in, $out, $err)
            : Command::main($args, $in, $out, $err);
        rewind($out);
        rewind($err);

        return [$status, (string)stream_get_contents($out), (string)stream_get_contents($err)];
    }
}

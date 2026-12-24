<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The index budget counts an entry as this render writes it, with the definitions of the file that the index stands in
 * (markup-carve/carve 8748).
 */
final class IndexBudget8748Test extends TestCase
{
    /**
     * @var int
     */
    private const INDEXES = 60;

    /**
     * @param string $source
     * @param array<string, array<string, array<string>>|bool> $options
     * @param array<string, string> $files
     */
    #[DataProvider('counted')]
    public function testWhatTheRenderWritesCounts(string $source, array $options = [], array $files = []): void
    {
        [$bytes, $links] = $this->indexes($source, $options, $files);

        self::assertGreaterThan(900000, $bytes);
        self::assertLessThan(1150000, $bytes);
        self::assertLessThan(self::INDEXES, $links);
    }

    /**
     * @return iterable<string, array{0: string, 1?: array<string, array<string, array<string>>|bool>, 2?: array<string, string>}>
     */
    public static function counted(): iterable
    {
        $deny = ['urlPolicy' => ['deny' => ['bar']]];

        yield 'a link that only the default policy denies' => [":index[[a](javascript:@)]\n\nI", $deny];
        yield 'an image that only the default policy denies' => [":index[![a](javascript:@)]\n\nI", $deny];

        $roundtrip = ['roundtrip' => true];

        yield 'the key of a reference' => [":index[[a][@]]\n\n[@]: /u\n\nI", $roundtrip];
        yield 'the key of a collapsed reference' => [":index[[@][]]\n\n[@]: /u\n\nI", $roundtrip];
        yield 'the attributes of a definition' => [":index[[a][r]]\n\n[r]: /u {title=@}\n\nI", $roundtrip];
        yield 'attributes that the reference overrides' => [":index[[a][r]{title=x}]\n\n[r]: /u {title=@}\n\nI", $roundtrip];
        yield 'the attributes of an image definition' => [":index[![a][r]]\n\n[r]: /u {#@}\n\nI", $roundtrip];
        yield 'the label of a footnote' => [":index[a[^@]]\n\n[^@]: note\n\nI", $roundtrip];

        yield 'raw HTML' => [":index[`@`{=html}]\n\nI"];
        yield 'an inline footnote' => [":index[a^[@]]\n\nI"];
        yield 'a link of a note inside a link' => [":index[[x^[y [z](/@)]](/u)]\n\nI"];
        yield 'an undefined footnote' => [":index[a[^n]{ping=foo:@}]\n\nI", ['urlPolicy' => ['deny' => ['foo']]]];
        yield 'the quotes of an undefined footnote' => [":index[a[^n]{title='" . str_repeat('"', 15000) . "'}]\n\nI"];
        yield 'the marks of many collapsed references' => [
            ':index[' . str_repeat('[r][] ', 500) . "]\n\n[r]: /u\n\nI",
            $roundtrip,
        ];

        yield 'a symbol' => [":index[:@:]\n\nI"];

        $long = "[r]: /u {title=@}\n\n";

        yield 'a definition of the child' => ["[r]: /u\n\n{{ c }}\n", [], ['c' => ":index[[a][r]]\n\n" . $long . 'I']];
        yield 'an index in the child' => [":index[[a][r]]\n\n[r]: /u\n\n{{ c }}\n", [], ['c' => $long . 'I']];
        yield 'an index in the parent' => [$long . "{{ c }}\n\nI", [], ['c' => ":index[[a][r]]\n\n[r]: /u\n"]];
        yield 'a definition around the child' => [$long . "{{ c }}\n", [], ['c' => ":index[[a][r]]\n\nI"]];
    }

    /**
     * @param string $source
     * @param array<string, array<string, array<string>>|bool> $options
     * @param array<string, string> $files
     */
    #[DataProvider('notCounted')]
    public function testWhatTheRenderDoesNotWriteDoesNotCount(string $source, array $options = [], array $files = []): void
    {
        self::assertSame(self::INDEXES, $this->indexes($source, $options, $files)[1]);
    }

    /**
     * @return iterable<string, array{0: string, 1?: array<string, array<string, array<string>>|bool>, 2?: array<string, string>}>
     */
    public static function notCounted(): iterable
    {
        $deny = ['urlPolicy' => ['deny' => ['foo']]];

        yield 'a link that only the render denies' => [":index[[a](foo:@)]\n\nI", $deny];
        yield 'an image that only the render denies' => [":index[![a](foo:@)]\n\nI", $deny];
        yield 'a definition that only the render denies' => [":index[[a][r]]\n\n[r]: foo:@\n\nI", $deny];
        yield 'a value of a URL list that only the render denies' => [":index[[a][r]]\n\n[r]: /u {ping=foo:@}\n\nI", $deny];
        yield 'the escapes of raw HTML that is written as it is' => [
            ':index[`' . str_repeat('&', 8000) . "`{=html}]\n\nI",
            ['rawHtml' => true],
        ];

        yield 'the bidirectional controls of raw HTML' => [':index[a`' . str_repeat("\u{202E}", 10000) . "`{=html}]\n\nI"];
        yield 'raw content of another format' => [":index[a`@`{=latex}]\n\nI"];
        yield 'a definition of the child, in the parent' => [
            "[r]: /u\n\n{{ c }}\n\nI",
            [],
            ['c' => ":index[[a][r]]\n\n[r]: /u {title=@}\n"],
        ];
    }

    /**
     * @param string $source With `@` for a long value and `I` for the indexes.
     * @param array<string, array<string, array<string>>|bool> $options
     * @param array<string, string> $files
     *
     * @return array{int, int} The bytes of the page and its back-links.
     */
    private function indexes(string $source, array $options, array $files): array
    {
        $filled = static fn (string $text): string => strtr(
            $text,
            ['@' => str_repeat('a', 30000), 'I' => str_repeat("::: index\n:::\n\n", self::INDEXES)],
        );
        $names = ['carve.index', 'carve.indexTerm'];
        $html = Carve::render($filled($source), Opts::of($options + [
            'extensions' => $names,
            'renderers' => array_fill_keys($names, 'standard'),
            'includes' => [
                'resolver' => static fn (array $request): array => isset($files[$request['path']])
                    ? ['text' => $filled($files[$request['path']]), 'id' => $request['path']] : ['error' => 'not-found'],
            ],
        ]));

        return [strlen($html), substr_count($html, 'href="#idx-')];
    }
}

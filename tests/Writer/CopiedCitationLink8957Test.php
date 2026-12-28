<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-117: a copied citation group takes no link or text behind it as the key of a reference. The citation keeps its `raw`.
 */
final class CopiedCitationLink8957Test extends TestCase
{
    /**
     * @var string
     */
    private const ESCAPED = '[@k, \\] [OK](ka)]';

    /**
     * @var string
     */
    private const LINKED = '[@k, [OK](ka)]';

    /**
     * @param array<array<string, mixed>> $nodes The children of a paragraph.
     * @param string $source
     * @param array<int> $lost The places of the lost nodes.
     * @param array<string> $targets The targets of the links that the source reads as.
     */
    #[DataProvider('paragraphs')]
    public function testTheLinkReadsBack(array $nodes, string $source, array $lost, array $targets): void
    {
        $written = Carve::writeWithDiagnostics(Carve::decodeTree((string)json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [['type' => 'paragraph', 'children' => $nodes]],
        ])));

        $this->assertSame($source . "\n", $written->source);
        $this->assertSame(
            array_map(static fn (int $at): string => 'structure-unspellable /children/0/children/' . $at, $lost),
            array_map(static fn ($entry): string => $entry->code->value . ' ' . $entry->path, $written->diagnostics),
        );
        preg_match_all('/<a href="([^"]*)">/', Carve::render($written->source), $links);
        $this->assertSame($targets, $links[1]);
    }

    /**
     * @return iterable<string, array{array<array<string, mixed>>, string, array<int>, array<string>}>
     */
    public static function paragraphs(): iterable
    {
        $link = self::link();
        $escaped = self::citation(self::ESCAPED);
        $linked = self::citation(self::LINKED);

        yield 'the ticket' => [[$escaped, $link], '\\[@k, \\] [OK](ka)][OK](ka)', [0], ['ka', 'ka']];
        yield 'citation without a link' => [[self::citation('[@k]'), $link], '\\[@k][OK](ka)', [0], ['ka']];
        yield 'citation with a link' => [[$linked, $link], '\\[@k, [OK](ka)][OK](ka)', [0], ['ka', 'ka']];
        yield 'another target' => [[$escaped, self::link('kb')], '\\[@k, \\] [OK](ka)][OK](kb)', [0], ['ka', 'kb']];
        yield 'escaped opening bracket' => [
            [self::citation('[@k, \\[ [OK](ka)]'), $link], '\\[@k, \\[ [OK](ka)][OK](ka)', [0], ['ka', 'ka'],
        ];

        yield 'link before and behind' => [
            [$link, $escaped, $link], '[OK](ka)\\[@k, \\] [OK](ka)][OK](ka)', [1], ['ka', 'ka', 'ka'],
        ];

        yield 'two citations' => [
            [$linked, self::citation('[@m, \\] [OK](ka)]'), $link],
            '[@k, [OK](ka)]\\[@m, \\] [OK](ka)][OK](ka)',
            [0, 1],
            ['ka', 'ka', 'ka'],
        ];

        yield 'the same citation twice' => [
            [$escaped, self::text(' x '), $escaped, $link],
            '[@k, \\] [OK](ka)] x \\[@k, \\] [OK](ka)][OK](ka)',
            [0, 2],
            ['ka', 'ka', 'ka'],
        ];

        yield 'unclosed citation before a text with a key' => [
            [self::citation('[@k, [OK](ka)'), self::citation('[@k]'), self::text('[OK][q]'), self::link('kb')],
            '\\[@k, [OK](ka)[@k]\\[OK]\\[q][OK](kb)',
            [0, 1],
            ['ka', 'kb'],
        ];

        yield 'text of a link behind the citation' => [
            [$linked, self::text('[x](y)')], '[@k, [OK](ka)]\\[x](y)', [0], ['ka'],
        ];

        yield 'text and link behind the citation' => [
            [$linked, self::text('[x]'), $link], '[@k, [OK](ka)]\\[x][OK](ka)', [0], ['ka', 'ka'],
        ];

        yield 'brackets of a text between citations' => [
            [$linked, self::citation('[@m, [OK](ka)]'), self::text('[]'), self::citation('[@k, [OK](ka)')],
            '[@k, [OK](ka)][@m, [OK](ka)]\\[][@k, [OK](ka)',
            [0, 1, 3],
            ['ka', 'ka', 'ka'],
        ];

        yield 'brackets of a text behind a citation over two lines' => [
            [$linked, self::citation("[@k,\n[OK](ka)]"), self::text('[]'), self::citation('[@k, [OK](ka)')],
            "[@k, [OK](ka)][@k,\n[OK](ka)]\\[][@k, [OK](ka)",
            [0, 1, 3],
            ['ka', 'ka', 'ka'],
        ];

        yield 'text with a key that only a citation holds' => [
            [self::citation('[@k, [OK][q]]'), self::text('[q]')], '[@k, [OK][q]]\\[q]', [0], [],
        ];

        yield 'text that stands is not reported' => [
            [
                $linked,
                ['type' => 'link', 'key' => 'q', 'namespace' => 'link', 'refForm' => 'full', 'children' => [self::text('OK')]],
                self::text(' '),
                $link,
                self::citation('[-@k; @m]'),
            ],
            '\\[@k, [OK](ka)][OK][q] [OK](ka)[-@k; @m]',
            [0, 4],
            ['ka', 'ka'],
        ];
    }

    /**
     * @param array<array<string, mixed>> $nodes The children of a paragraph.
     * @param string $source
     * @param array<string> $lost The paths of the reports below the paragraph.
     */
    #[DataProvider('neighbors')]
    #[DataProvider('enclosed')]
    #[DataProvider('definitions')]
    public function testTheNodesBesideTheCitationReadBack(array $nodes, string $source, array $lost): void
    {
        $definition = ['type' => 'link_reference_definition', 'key' => 'q', 'href' => 'u', 'namespace' => 'link'];
        $written = Carve::writeWithDiagnostics(Carve::decodeTree((string)json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [['type' => 'paragraph', 'children' => $nodes], $definition],
        ])));

        $this->assertSame($source . "\n\n[q]: u\n", $written->source);
        $this->assertSame(
            array_map(static fn (string $at): string => 'structure-unspellable /children/0/children/' . $at, $lost),
            array_map(static fn ($entry): string => $entry->code->value . ' ' . $entry->path, $written->diagnostics),
        );
    }

    /**
     * @return iterable<string, array{array<array<string, mixed>>, string, array<string>}>
     */
    public static function neighbors(): iterable
    {
        $link = self::link();
        $short = self::citation('[@k]');
        $reference = ['type' => 'link', 'key' => 'q', 'namespace' => 'link', 'refForm' => 'full', 'children' => [self::text('OK')]];

        yield 'text with the key of the reference behind it' => [
            [$short, self::text('[q]'), $reference], '[@k]\\[q][OK][q]', ['0'],
        ];

        yield 'open bracket of a text before the citation' => [
            [self::text('[q'), $short, $reference], '\\[q\\[@k][OK][q]', ['1'],
        ];

        yield 'open bracket of a text between citations' => [
            [$short, self::text('['), self::citation('[@m]'), $link], '\\[@k\\]\\[\\[@m\\][OK](ka)', ['0', '2'],
        ];

        yield 'citation and link in a span' => [
            [self::span(self::citation('[@m]'), $link)], '[\\[@m\\][OK](ka)]{.c}', ['0/children/0'],
        ];

        yield 'citation before a span with a citation and a link' => [
            [$short, self::span(self::citation('[@m]'), $link)],
            '\\[@k][\\[@m\\][OK](ka)]{.c}',
            ['0', '1/children/0'],
        ];

        yield 'citation that closes no highlight' => [
            [['type' => 'highlight', 'children' => [self::citation('[@m{=]'), $link]]],
            '{=\\[@m\\{=][OK](ka)=}',
            ['0/children/0'],
        ];

        yield 'citation with a link before a span with both' => [
            [self::citation(self::LINKED), self::span(self::citation('[@m, [B](kb)]'), $link), $short],
            '\\[@k, [OK](ka)][\\[@m, [B](kb)\\][OK](ka)]{.c}\\[@k]',
            ['0', '1/children/0', '2'],
        ];

        $shortcut = ['type' => 'link', 'key' => 'q', 'namespace' => 'link', 'refForm' => 'shortcut', 'children' => [self::text('q')]];

        yield 'text with a reference before the same shortcut' => [
            [self::citation(self::LINKED), self::text('[x][q]'), $shortcut, $short],
            '\\[@k, [OK](ka)]\\[x]\\[q][q]\\[@k]',
            ['0', '3'],
        ];

        yield 'text with a link before the citation' => [
            [
                self::text('[x](y)'),
                self::citation(self::LINKED),
                ['type' => 'link', 'href' => 'kc', 'children' => [self::text('[x](ka)')]],
            ],
            '\\[x](y)\\[@k, [OK](ka)][\\[x\\](ka)](kc)',
            ['1'],
        ];

        yield 'text with a reference before a link with a citation and a link' => [
            [
                self::text('[x][q]'),
                ['type' => 'link', 'href' => 'kc', 'children' => [$short, $link]],
                $shortcut,
            ],
            '\\[x]\\[q][[@k][OK](ka)](kc)[q]',
            ['1/children/0', '1/children/1'],
        ];

        yield 'citation of two brackets in a link behind a citation' => [
            [$short, ['type' => 'link', 'href' => 'kc', 'children' => [self::citation('[@k][q]'), $short]]],
            '\\[@k][[@k][q][@k]](kc)',
            ['0', '1/children/0', '1/children/1'],
        ];
    }

    /**
     * The closing bracket of a text in brackets would close the node around it.
     *
     * @return iterable<string, array{array<array<string, mixed>>, string, array<string>}>
     */
    public static function enclosed(): iterable
    {
        $short = self::citation('[@k]');
        $brackets = self::text('[]');
        $link = self::link();
        $note = static fn (array ...$nodes): array => ['type' => 'inline_footnote', 'children' => $nodes];

        yield 'span' => [[self::span($short, $brackets)], '[[@k]\\[\\]]{.c}', ['0/children/0']];
        yield 'span before a citation and a link' => [
            [self::span($short, $brackets), self::citation('[@k][q]'), $link],
            '[[@k]\\[\\]]{.c}[@k][q][OK](ka)',
            ['0/children/0', '1'],
        ];

        yield 'link' => [
            [['type' => 'link', 'href' => 'kc', 'children' => [$short, $brackets]], $link],
            '[[@k]\\[\\]](kc)[OK](ka)',
            ['0/children/0'],
        ];

        yield 'footnote' => [[$note($short, $brackets), $link], '^[[@k]\\[\\]][OK](ka)', ['0/children/0']];
        yield 'strong in a span' => [
            [self::span(['type' => 'strong', 'children' => [$short, self::text('[x]')]])],
            '[*[@k]\\[x\\]*]{.c}',
            ['0/children/0/children/0'],
        ];
    }

    /**
     * @return iterable<string, array{array<array<string, mixed>>, string, array<string>}>
     */
    public static function definitions(): iterable
    {
        $named = self::citation('[@k, [q]]');

        yield 'citation with a reference' => [[$named], '[@k, [q]]', ['0']];
        yield 'citation with a reference before a link' => [[$named, self::link()], '\\[@k, [q]][OK](ka)', ['0']];

        yield 'mention that a citation holds too' => [
            [['type' => 'mention', 'kind' => 'user', 'target' => 'k'], self::text(' X'), self::citation('@k')], '@k X@k', ['2'],
        ];
    }

    public function testALossBesideTheCitationKeepsTheLink(): void
    {
        $nodes = [self::text("a\n\nb [q] "), self::citation(self::LINKED), self::link()];
        $written = Carve::writeWithDiagnostics(Carve::decodeTree((string)json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                ['type' => 'paragraph', 'children' => $nodes],
                ['type' => 'link_reference_definition', 'key' => 'q', 'href' => 'u', 'namespace' => 'link'],
            ],
        ])));

        $this->assertSame("a\n\nb \\[q] \\[@k, [OK](ka)][OK](ka)\n\n[q]: u\n", $written->source);
        $this->assertSame(
            ['field-unspellable /children/0/children/0/value', 'structure-unspellable /children/0/children/1'],
            array_map(static fn ($entry): string => $entry->code->value . ' ' . $entry->path, $written->diagnostics),
        );
    }

    /**
     * @param array<array<string, mixed>> $nodes The children of a paragraph.
     * @param string $source
     * @param array<string> $lost
     */
    #[DataProvider('abbreviations')]
    public function testACitationIsReadWithTheAbbreviations(array $nodes, string $source, array $lost): void
    {
        $written = Carve::writeWithDiagnostics(Carve::decodeTree((string)json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                ['type' => 'paragraph', 'children' => $nodes],
                ['type' => 'link_reference_definition', 'key' => 'q', 'href' => 'u', 'namespace' => 'link'],
                ['type' => 'abbreviation_def', 'key' => 'HTML', 'expansion' => 'Hyper', 'namespace' => 'abbr'],
            ],
        ])));

        $this->assertSame($source . "\n\n[q]: u\n\n*[HTML]: Hyper\n", $written->source);
        $this->assertSame($lost, array_map(static fn ($entry): string => (string)$entry->path, $written->diagnostics));
    }

    /**
     * @return iterable<string, array{array<array<string, mixed>>, string, array<string>}>
     */
    public static function abbreviations(): iterable
    {
        $shortcut = ['type' => 'link', 'key' => 'q', 'namespace' => 'link', 'refForm' => 'shortcut', 'children' => [self::text('q')]];
        $first = '/children/0/children/0';

        yield 'before a shortcut' => [[self::citation('[@k, HTML [q]]'), $shortcut], '\\[@k, HTML [q]][q]', [$first]];

        yield 'in another citation' => [
            [self::citation('[@k, HTML]'), self::text(' '), self::citation('[@k, [q]]'), $shortcut],
            '[@k, HTML] \\[@k, [q]][q]',
            [$first, '/children/0/children/2'],
        ];

        yield 'beside another loss' => [
            [self::text("a\n\nb "), self::citation('[@k, HTML [OK](ka)]'), self::link()],
            "a\n\nb \\[@k, HTML [OK](ka)][OK](ka)",
            [$first . '/value', '/children/0/children/1'],
        ];
    }

    public function testACitationStaysAsCopiedWhereOnlyAReportIsMissing(): void
    {
        $shortcut = ['type' => 'link', 'key' => 'q', 'namespace' => 'link', 'refForm' => 'shortcut', 'children' => [self::text('q')]];
        $span = self::span(self::text('[x]'), self::citation('[@k, *b*]'), self::citation('[@k, `c]`]'));
        $written = Carve::writeWithDiagnostics(Carve::decodeTree((string)json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                ['type' => 'paragraph', 'children' => [$span, self::text('[x]{.c}'), $shortcut]],
                ['type' => 'paragraph', 'children' => [self::citation('[@k, [q]]')]],
                ['type' => 'link_reference_definition', 'key' => 'q', 'href' => 'u', 'namespace' => 'link'],
            ],
        ])));

        $this->assertSame("[[x][@k, *b*][@k, `c]`]]{.c}\\[x]{.c}[q]\n\n[@k, [q]]\n\n[q]: u\n", $written->source);
    }

    /**
     * `[q]` has no definition, so it is lost with a report.
     */
    public function testATextBehindTheCitationGivesNoReference(): void
    {
        $shortcut = ['type' => 'link', 'key' => 'q', 'namespace' => 'link', 'refForm' => 'shortcut', 'children' => [self::text('q')]];
        $write = static fn (array ...$nodes): string => Carve::writeWithDiagnostics(Carve::decodeTree((string)json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [['type' => 'paragraph', 'children' => $nodes]],
        ])))->source;

        $this->assertSame(
            "\\[q][OK](ka)\\[@k]\\[x]\\[q]\n",
            $write($shortcut, self::link(), self::citation('[@k]'), self::text('[x][q]')),
        );
        // The shortcut itself can join the citation: it reads as its text.
        $this->assertSame("[@k][q]\n", $write(self::citation('[@k]'), $shortcut));
    }

    public function testATextInAnotherBlockGivesNoLink(): void
    {
        $citation = self::citation(self::LINKED);
        $written = Carve::writeWithDiagnostics(Carve::decodeTree((string)json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                ['type' => 'paragraph', 'children' => [$citation, self::text('[x]{.c}')]],
                ['type' => 'paragraph', 'children' => [self::text('[x][q]'), self::link(), $citation]],
                ['type' => 'paragraph', 'children' => [self::citation('[@k, [x][q]]')]],
                ['type' => 'link_reference_definition', 'key' => 'q', 'href' => 'u', 'namespace' => 'link'],
            ],
        ])));

        $this->assertStringContainsString("\n\\[x]\\[q][OK](ka)\\[@k, [OK](ka)]\n", $written->source);
        $this->assertCount(3, $written->diagnostics);
    }

    public function testTheTextOfATableCellIsNotReported(): void
    {
        $cell = [
            'type' => 'table_cell',
            'header' => false,
            'children' => [
                [
                    'type' => 'cell_paragraph',
                    'children' => [self::citation('[@k]'), self::link(), ['type' => 'soft_break']],
                ],
            ],
        ];
        $body = ['type' => 'table_body', 'children' => [['type' => 'table_row', 'children' => [$cell]]]];
        $written = Carve::writeWithDiagnostics(Carve::decodeTree((string)json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [['type' => 'table', 'columns' => [['type' => 'table_column']], 'children' => [$body]]],
        ])));

        $this->assertSame("| \\[@k][OK](ka) |\n", $written->source);
        $at = 'structure-unspellable /children/0/children/0/children/0/children/0/children/0/children/';
        $this->assertSame(
            [$at . '0', $at . '2'],
            array_map(static fn ($entry): string => $entry->code->value . ' ' . $entry->path, $written->diagnostics),
        );
    }

    /**
     * @param array<string, mixed> $nodes
     *
     * @return array<string, mixed>
     */
    private static function span(array ...$nodes): array
    {
        return ['type' => 'span', 'attrs' => ['classes' => ['c']], 'children' => $nodes];
    }

    /**
     * @return array<string, mixed>
     */
    private static function citation(string $raw): array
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
    private static function link(string $target = 'ka'): array
    {
        return ['type' => 'link', 'href' => $target, 'children' => [self::text('OK')]];
    }

    /**
     * @return array<string, mixed>
     */
    private static function text(string $value): array
    {
        return ['type' => 'text', 'value' => $value];
    }
}

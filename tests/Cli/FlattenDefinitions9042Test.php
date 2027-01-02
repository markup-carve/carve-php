<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Ast\AstVersion;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableColumn;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Cli\Command;
use MarkupCarve\Carve\Cli\IncludeSplice;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#9042: a definition or a later typed metadata block that an include brought into a container is written at the
 * top level, directly after the outermost block that holds the include (C2-T-047, C2-A-049, C2-A-052, C2-W-055).
 */
final class FlattenDefinitions9042Test extends TestCase
{
    /**
     * @var array<string, string>
     */
    private const FILES = [
        'def.crv' => "[k]: /u\n",
        'head.crv' => "= H\n",
        'empty.crv' => '',
        'title1.crv' => "::: list-table \"t[^n]\"\n- - a\n:::\n\n[^n]: one\n",
        'title2.crv' => "::: list-table \"t[^n]\"\n- - a\n:::\n\n[^n]: two\n",
        'a.crv' => "hi[^n]\n\n[^n]: note\n",
        'b.crv' => "ho[^m]\n\n[^m]: more\n",
        's.crv' => "v {{ \$v }}\n\n{\$v}: one\n",
        'link.crv' => "[t][k]\n\n[k]: /u\n",
        'abbr.crv' => "The AB\n\n*[AB]: Expansion\n",
        'cite.crv' => "See [@c]\n\n[@c]: Author\n",
        'meta.crv' => "---\nt: 1\n---\n\nbefore\n\n{.m}\n---yaml\nx: 1\n---\n\nafter\n",
        'all.crv' => "[t][k] w[^n]\n\n[^n]: note\n\nAB\n\n*[AB]: Expansion\n\n[k]: /u\n\n{\$v}: one\n",
        'inner.crv' => "in\n\n{{ a.crv }}\n\n*[AB]: Expansion\n",
        'quoted.crv' => "> {{ a.crv }}\n\nend\n",
        'note.crv' => "w[^o]\n\n[^o]: outer\n\n  {{ a.crv }}\n\n*[AB]: Expansion\n",
        'div.crv' => "::: a\nx[^d]\n:::\n\n[^d]: note\n",
    ];

    private string $cwd;

    private string $dir;

    protected function setUp(): void
    {
        $this->cwd = (string)getcwd();
        $this->dir = sys_get_temp_dir() . '/carve-9042-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        chdir($this->dir);
        foreach (['main.crv' => ''] + self::FILES as $name => $text) {
            file_put_contents($name, $text);
        }
    }

    protected function tearDown(): void
    {
        chdir($this->cwd);
        foreach (['main.crv', ...array_keys(self::FILES)] as $name) {
            unlink($this->dir . '/' . $name);
        }
        rmdir($this->dir);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function projects(): array
    {
        $note = "\n[^n]: note\n";

        return [
            'quote' => ["> {{ a.crv }}\n", "> hi[^n]\n" . $note],
            'item' => ["- x\n\n  {{ a.crv }}\n", "- x\n\n  hi[^n]\n" . $note],
            'div' => ["::: q\n{{ a.crv }}\n:::\n", "::: q\nhi[^n]\n:::\n" . $note],
            'item in a quote' => ["> - {{ a.crv }}\n>\n> y\n", "> - hi[^n]\n>\n> y\n" . $note],
            'footnote body' => [
                "w[^w]\n\n[^w]: foot\n\n  {{ a.crv }}\n\nz\n",
                "w[^w]\n\n[^w]: foot\n\n  hi[^n]\n" . $note . "\nz\n",
            ],
            'list table cell' => [
                "::: list-table\n- - a\n  - {{ a.crv }}\n:::\n",
                "::: list-table\n- - a\n  - hi[^n]\n:::\n" . $note,
            ],
            'tabs' => [
                ":::: tabs\n::: tab \"A\"\n{{ a.crv }}\n:::\n::::\n",
                ":::: tabs\n::: tab \"A\"\nhi[^n]\n:::\n::::\n" . $note,
            ],
            'nested include, in source order' => [
                "> {{ inner.crv }}\n",
                "> in\n>\n> hi[^n]\n" . $note . "\n*[AB]: Expansion\n",
            ],
            'container in an included file' => ["{{ quoted.crv }}\n", "> hi[^n]\n" . $note . "\nend\n"],
            'include in a definition that leaves its container' => [
                "> {{ note.crv }}\n",
                "> w[^o]\n\n[^o]: outer\n\n  hi[^n]\n" . $note . "\n*[AB]: Expansion\n",
            ],
            'two includes in one block' => [
                "> {{ a.crv }}\n>\n> {{ b.crv }}\n",
                "> hi[^n]\n>\n> ho[^m]\n" . $note . "\n[^m]: more\n",
            ],
            'an include deeper than the next one' => [
                "::: q\n> {{ a.crv }}\n\n{{ b.crv }}\n:::\n",
                "::: q\n> hi[^n]\n\nho[^m]\n:::\n" . $note . "\n[^m]: more\n",
            ],
            'before the next block' => ["> {{ s.crv }}\n\n{\$v}: two\n", "> v {{ \$v }}\n\n{\$v}: one\n\n{\$v}: two\n"],
            'link definition' => ["> {{ link.crv }}\n", "> [t][k]\n\n[k]: /u\n"],
            'abbreviation' => ["> {{ abbr.crv }}\n", "> The AB\n\n*[AB]: Expansion\n"],
            'citation' => ["> {{ cite.crv }}\n", "> See [@c]\n\n[@c]: Author\n"],
            'later metadata' => ["> {{ meta.crv }}\n", "> before\n>\n> after\n\n{.m}\n---yaml\nx: 1\n---\n"],
            'each kind in one file' => [
                "> {{ all.crv }}\n",
                "> [t][k] w[^n]\n>\n> AB\n" . $note . "\n*[AB]: Expansion\n\n[k]: /u\n\n{\$v}: one\n",
            ],
            'top level' => [
                "x\n\n{{ all.crv }}\n\ny\n",
                "x\n\n[t][k] w[^n]\n" . $note . "\nAB\n\n*[AB]: Expansion\n\n[k]: /u\n\n{\$v}: one\n\ny\n",
            ],
            'a heading that the shift clamps' => ["{{ head.crv @shift:-1 }}\n", "= H\n"],
            'included divs count for the run around them' => [
                "::: q\n{{ div.crv }}\n:::\n",
                ":::: q\n::: a\nx[^d]\n:::\n::::\n\n[^d]: note\n",
            ],
        ];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function emptied(): array
    {
        $link = "\n[k]: /u\n";

        return [
            'item' => ["- {{ def.crv }}\n- b\n", "- %%\n- b\n" . $link],
            'task item' => ["- [x] {{ def.crv }}\n", "- [x] %%\n" . $link],
            'item that held an empty file' => ["- {{ empty.crv }}\n- b\n", "- %%\n- b\n"],
            'description' => [":: t\n: {{ def.crv }}\n", ":: t\n: %%\n" . $link],
            'note' => ["x[^q]\n\n[^q]: {{ def.crv }}\n", "x[^q]\n\n[^q]: {%%}\n" . $link],
        ];
    }

    #[DataProvider('emptied')]
    public function testABodyThatHeldNothingElseKeepsAnEmptyComment(string $source, string $expected): void
    {
        self::assertSame([0, $expected, ''], $this->flatten($source));
    }

    #[DataProvider('projects')]
    public function testTheDefinitionsFollowTheOutermostBlock(string $source, string $flat): void
    {
        self::assertSame([0, $flat, ''], $this->flatten($source));
    }

    public function testOneKeyTwiceIsFlattenChanged(): void
    {
        self::assertSame(
            [1, '', "carve[flatten-changed]: main.crv: flattened source renders differently\n"],
            $this->flatten("> {{ a.crv }}\n\n> {{ a.crv }}\n"),
        );
    }

    /**
     * No source puts an include into a cell of a pipe table, and a tree can hold one.
     */
    public function testADefinitionLeavesATableCellWithBlocks(): void
    {
        $text = static fn (string $value): Paragraph => new Paragraph([new Text($value)]);
        $include = static fn (string $key): IncludeNode => new IncludeNode(
            $key . '.crv',
            file: $key . '.crv',
            children: [$text($key), new Footnote([$text('note')], $key, 'footnote')],
        );
        $row = static fn (TableCell ...$cells): TableRow => new TableRow(array_values($cells));
        $table = new Table([
            new TableBody([
                $row(new TableCell([$include('a')], false), new TableCell([new CellParagraph([new Text('x')])], false)),
                $row(new TableCell([$include('b')], false), new TableCell([$include('c')], false)),
            ]),
        ], [new TableColumn(), new TableColumn()]);

        $flat = (new IncludeSplice([]))->document(new Document([$table, $text('end')], AstVersion::CURRENT));

        self::assertInstanceOf(Table::class, $flat->children[0]);
        self::assertSame(['a', 'b', 'c'], array_map(
            static fn ($node): ?string => $node instanceof Footnote ? $node->key : null,
            array_slice($flat->children, 1, 3),
        ));
        self::assertEquals($text('end'), $flat->children[4] ?? null);
    }

    public function testAnExtensionThatClaimsTheContainerKeepsNoDirective(): void
    {
        self::assertSame(
            [0, "::: details \"T\"\nhi[^n]\n:::\n\n[^n]: note\n", ''],
            $this->flatten("::: details \"T\"\n{{ a.crv }}\n:::\n", ['--option', 'extensions=["carve.details"]']),
        );
    }

    public function testAnExtensionHidesNoChangeOfThePlainRender(): void
    {
        $source = "{{ title1.crv }}\n\n{{ title2.crv }}\n";

        self::assertSame(1, $this->flatten($source)[0]);
        self::assertSame(1, $this->flatten($source, ['--option', 'extensions=["carve.listTable"]'])[0]);
    }

    public function testAnUnknownExtensionIsAUsageErrorWhateverTheIncludesDo(): void
    {
        foreach (['{{ a.crv }}', '{{ missing.crv }}'] as $source) {
            self::assertSame(2, $this->flatten($source . "\n", ['--option', 'extensions=["bad"]'])[0]);
        }
    }

    public function testALongDescriptionIsSplicedAndEachDocumentStartsAfresh(): void
    {
        $text = static fn (string $value): Paragraph => new Paragraph([new Text($value)]);
        $note = new Footnote([$text('note')], 'a', 'footnote');
        $include = new IncludeNode('a.crv', file: 'a.crv', children: [$text('a'), $note]);
        $image = new Image('u', 'alt', longDescription: [$include]);
        $splice = new IncludeSplice([]);
        $document = new Document([new Paragraph([$image])], AstVersion::CURRENT);
        $expected = [
            new Paragraph([new Image('u', 'alt', longDescription: [$text('a')])]),
            $note,
        ];

        self::assertEquals($expected, $splice->document($document)->children);
        self::assertEquals($expected, $splice->document($document)->children);
    }

    /**
     * @param string $source
     * @param list<string> $flags
     *
     * @return array{int, string, string}
     */
    private function flatten(string $source, array $flags = []): array
    {
        file_put_contents($this->dir . '/main.crv', $source);
        $in = fopen('php://temp', 'r+');
        $out = fopen('php://temp', 'r+');
        $err = fopen('php://temp', 'r+');
        self::assertIsResource($in);
        self::assertIsResource($out);
        self::assertIsResource($err);
        $status = Command::main(['flatten', ...$flags, 'main.crv'], $in, $out, $err);

        return [$status, (string)stream_get_contents($out, offset: 0), (string)stream_get_contents($err, offset: 0)];
    }
}

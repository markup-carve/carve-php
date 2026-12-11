<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\ImportTree;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Test\Support\RoundTrip;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// Ports carve-js import/test/html-orphan-description-7222.test.ts.
final class HtmlOrphanDescription7222Test extends TestCase
{
    /**
     * @return array<string, array{string, string, array<string>}>
     */
    public static function cases(): array
    {
        return [
            'orphan before list' => [
                '<dl><dd>Orphan</dd><dt>T</dt><dd>D</dd></dl>',
                "Orphan\n\n:: T\n: D\n",
                ['import-structure-repaired'],
            ],
            'nested list in orphan' => [
                '<dl><dd><dl><dt>x</dt><dd>y</dd></dl></dd><dt>t</dt><dd>d</dd></dl>',
                ":: x\n: y\n\n\n\n:: t\n: d\n",
                ['import-structure-repaired'],
            ],
            'div groups and siblings' => [
                '<p>Before</p><dl><div><dd>A</dd><dd>B</dd></div><div><dt>T</dt><dd>D</dd></div></dl><p>After</p>',
                "Before\n\nA\n\nB\n\n:: T\n: D\n\nAfter\n",
                ['import-structure-repaired', 'import-structure-repaired'],
            ],
            'every entry orphaned' => [
                '<dl><dd>A</dd><dd><p>B</p></dd></dl>',
                "A\n\nB\n",
                ['import-structure-repaired', 'import-structure-repaired'],
            ],
            'orphan attributes' => [
                '<dl><dd id="orphan" lang="fr">Orphan</dd><dt>T</dt><dd>D</dd></dl>',
                "{#orphan :fr}\n:::\nOrphan\n:::\n\n:: T\n: D\n",
                ['import-structure-repaired'],
            ],
            'list attributes with no term' => [
                '<dl id="list" lang="fr"><dd>Orphan</dd></dl>',
                "{#list :fr}\n:::\nOrphan\n:::\n",
                ['import-structure-repaired'],
            ],
            'list language over both parts' => [
                '<dl id="list" lang="fr"><dd>Bonjour</dd><dt>T</dt><dd>D</dd></dl>',
                "{#list :fr}\n:::\nBonjour\n\n:: T\n: D\n:::\n",
                ['import-structure-repaired'],
            ],
        ];
    }

    /**
     * @param string $html
     * @param string $source
     * @param array<string> $codes
     */
    #[DataProvider('cases')]
    public function testImport(string $html, string $source, array $codes): void
    {
        $result = Carve::importDocument($html, ...Opts::import(['from' => 'html']));

        self::assertSame($source, $result->source);
        self::assertSame($codes, array_map(static fn ($diagnostic): string => $diagnostic->code->value, $result->diagnostics));
        self::assertSame(Carve::render(Opts::doc(ImportTree::array($result))), Carve::render($result->source));
    }

    public function testRoundTripProjectionAfterAnEmptyTerm(): void
    {
        foreach ([":: %% c\n: d", "{FOO=bar}\n:: %%\n: A\n", "{lang=fr}\n:: %%\n: A\n"] as $source) {
            [$verdict, $expected, $got] = RoundTrip::check($source);

            self::assertSame('equal', $verdict);
            self::assertSame($expected, $got);
        }
    }
}

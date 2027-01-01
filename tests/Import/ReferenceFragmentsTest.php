<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A reference definition gets the heading's own spelling and the report; its uses follow it.
 */
final class ReferenceFragmentsTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: list<string>}>
     */
    public static function sources(): array
    {
        return [
            'full use' => [
                "# Hello\n\n[go][r]\n\n[r]: #hello\n",
                "= Hello\n\n[go][r]\n\n[r]: #Hello\n",
                ['/children/2'],
            ],
            'every form of use, one report per definition' => [
                "# Hello\n\n![x][i] [go][r] [r][] [r]\n\n[r]: #hello\n[i]: #HELLO \"t\"\n",
                "= Hello\n\n![x][i] [go][r] [r][] [r]\n\n[r]: #Hello\n\n[i]: #Hello \"t\"\n",
                ['/children/2', '/children/3'],
            ],
            'unused definition and one without a heading' => [
                "# Hello\n\n[u]: #hellO\n[n]: #nope\n",
                "= Hello\n\n[u]: #Hello\n\n[n]: #nope\n",
                ['/children/1'],
            ],
            'use in a table cell' => [
                "# Hello\n\n| [a][r] |\n|---|\n\n[r]: #hello\n",
                "= Hello\n\n|= [a][r] |\n\n[r]: #Hello\n",
                ['/children/2'],
            ],
            'a link behind an abbreviation' => [
                "# Hello\n\nABC [a](#hello)\n\n*[ABC]: x\n",
                "= Hello\n\nABC [a](#Hello)\n\n*[ABC]: x\n",
                ['/children/1/children/2'],
            ],
            'two headings that differ in case only' => [
                "# Foo\n\n# FOO\n\n[a][r]\n\n[r]: #fOO\n",
                "= Foo\n\n= FOO\n\n[a][r]\n\n[r]: #fOO\n",
                [],
            ],
            // carve#8832: the GitHub anchor of a heading comes before its id in another case.
            'the anchor of one of two headings that differ in case only' => [
                "# Foo\n\n# FOO\n\n[a][r]\n\n[r]: #foo\n",
                "= Foo\n\n= FOO\n\n[a][r]\n\n[r]: #Foo\n",
                ['/children/3'],
            ],
        ];
    }

    /**
     * @param string $source
     * @param string $expected
     * @param list<string> $paths
     */
    #[DataProvider('sources')]
    public function testDefinitionIsRewritten(string $source, string $expected, array $paths): void
    {
        $result = Carve::importDocument($source, ...Opts::import(['from' => 'gfm']));
        $reported = [];
        foreach ($result->diagnostics as $entry) {
            $row = $entry->jsonSerialize();
            if ($row['code'] === 'link-fragment-case-rewritten') {
                $reported[] = $row['path'];
            }
        }

        $this->assertSame($expected, $result->source);
        $this->assertSame($paths, $reported);
    }

    public function testPublishedHeadingIdIsTheOneThatFragmentsMatch(): void
    {
        $result = Carve::importDocument(
            "# Hello\n\n[go][r] [in](#Hello)\n\n[r]: #hello\n",
            ...Opts::import(['from' => 'gfm', 'preserveHeadingIds' => ['hello']]),
        );

        $this->assertSame("{#hello}\n= Hello\n\n[go][r] [in](#hello)\n\n[r]: #hello\n", $result->source);
    }

    public function testAHeadingAnchorWinsOverTheIdOfAnInlineNote(): void
    {
        // carve#8832: no author wrote the id of the note.
        $source = "# Fn1\n\ntext^[note] [go][r] [in](#fn1)\n\n[r]: #fn1\n";
        $result = Carve::importDocument($source, ...Opts::import(['from' => 'gfm', 'inlineFootnotes' => true]));

        $this->assertSame("= Fn1\n\ntext^[note] [go][r] [in](#Fn1)\n\n[r]: #Fn1\n", $result->source);
    }
}

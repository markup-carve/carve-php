<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Cli\Command;
use MarkupCarve\Carve\Import\HtmlImporter;
use MarkupCarve\Carve\Test\Conformance\ImportClauseCasesTest;
use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\ImportTree;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The editor adapters of C2-M-102 to C2-M-110: the pinned `import` and `cli` clause cases.
 */
final class EditorAdapterTest extends TestCase
{
    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function adapterCases(): array
    {
        $out = [];
        foreach (Corpus::clauseCases() as $id => $case) {
            if (isset(ImportClauseCasesTest::KNOWN_FAIL[$id])) {
                continue;
            }
            if (preg_grep('/^C2-M-1(?:0[2-9]|10)$/', $case['clauses']) !== []) {
                $out[$id] = [$case];
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('adapterCases')]
    public function testPinnedAdapterCase(array $case): void
    {
        if ($case['kind'] === 'cli') {
            $this->cliCase($case);

            return;
        }
        $expected = $case['expected'];
        if (isset($expected['refusal'])) {
            try {
                HtmlImporter::import($case['html'], $case['options']);
                $this->fail('no CarveOptionError');
            } catch (CarveOptionError) {
                $this->addToAssertionCount(1);
            }

            return;
        }
        $result = HtmlImporter::import($case['html'], $case['options']);
        if (isset($expected['children'])) {
            $this->assertSame(Corpus::sorted($expected['children']), Corpus::sorted(ImportTree::array($result)['children']));
        }
        foreach ($expected['diagnostics'] ?? [] as $code) {
            $this->assertContains(is_array($code) ? $code['code'] : $code, $result->codes());
        }
        if (($expected['diagnosticsComplete'] ?? false) === true) {
            $codes = array_map(
                static fn (string|array $code): string => is_array($code) ? $code['code'] : $code,
                $expected['diagnostics'] ?? [],
            );
            $this->assertSame($codes, $result->codes());
        }
        $this->assertSame($expected['carve'], $result->source);
    }

    public function testTheHubRefusesAnAdapter(): void
    {
        $this->assertSame("a\n", Carve::importDocument('a', ...Opts::import(['from' => 'markdown', 'adapter' => 'generic']))->source);
        $this->expectException(CarveOptionError::class);
        Carve::importDocument('a', ...Opts::import(['from' => 'gfm', 'adapter' => 'google-docs']));
    }

    public function testParseRefusesTheImportOption(): void
    {
        $this->expectException(CarveOptionError::class);
        Carve::parse('a', Opts::of(['adapter' => 'word']));
    }

    /**
     * C2-M-104, C2-M-107: a reference repeated outside the notes binds to the same note, and the keys skip a key that a
     * footnote section of the input gives.
     */
    public function testRepeatedReferenceAndTakenKey(): void
    {
        $html = '<p>a<a href="#n" id="r">1</a> b<a href="#n">1</a> c<a role="doc-noteref" href="#fn1">x</a></p>'
            . '<div><p><a href="#r" id="n">1</a> N</p></div>'
            . '<section role="doc-endnotes"><ol><li id="fn1"><p>Old</p></li></ol></section>';
        $result = HtmlImporter::import($html, ['adapter' => 'word']);
        $this->assertStringStartsWith("a[^2] b[^2] c[^1]\n", $result->source);
        $this->assertStringEndsWith("[^1]: Old\n\n[^2]: N\n", $result->source);
    }

    /**
     * C2-M-109: the comments of nested wrappers the notes empty take the place of the outer one in document order, and
     * a wrapper that keeps content keeps its comments.
     */
    public function testCommentsOfDroppedWrappersKeepTheirOrder(): void
    {
        $html = '<p>a<a href="#n" id="r">1</a></p>'
            . '<div><!--1--><div id="w"><!--2--><div><p><a href="#r" id="n">1</a> N</p></div><!--3--></div><!--4--></div>'
            . '<div><!--5--><p>kept</p></div>';
        $result = HtmlImporter::import($html, ['adapter' => 'google-docs', 'rawHtml' => true]);
        $this->assertSame(
            ['<!--1-->', '<!--2-->', '<!--3-->', '<!--4-->', '<!--5-->'],
            array_values(array_filter(
                explode("\n", $result->source),
                static fn (string $line): bool => str_starts_with($line, '<!--'),
            )),
        );
        $this->assertStringContainsString("[^1]: N\n", $result->source);
    }

    /**
     * @param array<string, mixed> $case
     */
    private function cliCase(array $case): void
    {
        $in = fopen('php://memory', 'r+');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        $this->assertNotFalse($in);
        $this->assertNotFalse($out);
        $this->assertNotFalse($err);
        fwrite($in, $case['stdin'] ?? '');
        rewind($in);
        $status = Command::main($case['args'], $in, $out, $err);
        rewind($out);
        rewind($err);
        $expected = $case['expected'];
        $this->assertSame($expected['status'], $status);
        if (isset($expected['stdout'])) {
            $this->assertSame($expected['stdout'], (string)stream_get_contents($out));
        }
        if (isset($expected['stderrCategory'])) {
            $this->assertStringStartsWith('carve[' . $expected['stderrCategory'] . ']:', (string)stream_get_contents($err));
        }
    }
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use ImportTableGenerator;
use MarkupCarve\Carve\Import\HtmlImporter;
use MarkupCarve\Carve\Import\HtmlParser;
use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\Held;
use MarkupCarve\Carve\Test\Support\ImportTree;
use MarkupCarve\Carve\Test\Support\WrittenSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The `import` entries of the conformance corpus: the children of the document and the codes of the `Reported:` line.
 */
final class ImportCorpusTest extends TestCase
{
    /**
     * Where the libxml parser builds another tree than the HTML Standard's: it knows no `<wbr>` as a void element, so the
     * text after it becomes its content and is dropped with it.
     *
     * @var array<string, string>
     */
    public const LEGACY_DIFFERS = [
        'import-html-39' => 'libxml reads `<wbr>` as a container, so `b` is its content',
    ];

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function importExamples(): array
    {
        $out = [];
        foreach (Corpus::examples('import') as $id => $example) {
            $out[$id] = [$example];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $example
     *
     * @return void
     */
    #[DataProvider('importExamples')]
    public function testImportExample(array $example): void
    {
        if (!HtmlParser::html5() && isset(self::LEGACY_DIFFERS[$example['id']])) {
            $this->markTestSkipped(self::LEGACY_DIFFERS[$example['id']]);
        }
        Held::run($example['id'], function () use ($example): void {
            $result = HtmlImporter::import($example['html'], $example['options']);
            $this->assertSame(Corpus::sorted($example['expected']['children']), Corpus::sorted(ImportTree::array($result)['children']));
            foreach ($example['expected']['diagnostics'] ?? [] as $code) {
                $this->assertContains($code, $result->codes());
            }
            $stated = $example['expected']['diagnostics'] ?? [];
            $reported = $result->codes();
            sort($stated);
            sort($reported);
            if (!WrittenSource::ofEngine()->conforms($example['expected']['carve'], $result->source, $stated === $reported)) {
                $this->assertSame($example['expected']['carve'], $result->source);
            }
        });
    }

    /**
     * The libxml fallback gives the same trees; an older libxml may differ on the entries of `LEGACY_DIFFERS`.
     *
     * @param array<string, mixed> $example
     *
     * @return void
     */
    #[DataProvider('importExamples')]
    public function testLegacyParserGivesTheSameTree(array $example): void
    {
        if (!HtmlParser::html5()) {
            $this->markTestSkipped('only the libxml parser exists on this PHP');
        }
        $html5 = HtmlImporter::import($example['html'], $example['options']);
        $legacy = HtmlImporter::import($example['html'], $example['options'], true);
        // A newer libxml (2.15) reads these entries as the HTML Standard does.
        $differs = Corpus::sorted(ImportTree::array($html5)) !== Corpus::sorted(ImportTree::array($legacy));
        if ($differs && isset(self::LEGACY_DIFFERS[$example['id']])) {
            $this->markTestSkipped(self::LEGACY_DIFFERS[$example['id']]);
        }
        $this->assertSame(Corpus::sorted(ImportTree::array($html5)), Corpus::sorted(ImportTree::array($legacy)));
        $this->assertSame($html5->codes(), $legacy->codes());
    }

    public function testParserIsTheHtmlStandardOneWherePhpHasIt(): void
    {
        $this->assertSame(class_exists('Dom\HTMLDocument'), HtmlParser::html5());
        $this->assertTrue(HtmlParser::available());
    }

    public function testImportTablesMatchSpecData(): void
    {
        $root = dirname(__DIR__, 2);
        require_once $root . '/scripts/ImportTableGenerator.php';
        $this->assertSame(
            ImportTableGenerator::generate($root . '/spec/data'),
            (string)file_get_contents($root . '/src/Generated/ImportTables.php'),
            'ImportTables.php is out of date: run php scripts/generate-tables.php',
        );
    }
}

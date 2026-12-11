<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Import\HtmlImporter;
use MarkupCarve\Carve\Import\ImportInputError;
use MarkupCarve\Carve\Import\ImportResult;
use MarkupCarve\Carve\Json\TreeReader;
use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\ImportTree;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * carve-php#5627: an import result holds one form of the tree; the document array is decoded when it is read.
 */
final class ImportLazyDocumentTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function imports(): array
    {
        return [
            'html' => ['html', '<p><em>a</em> <a href="u">b</a></p><ul><li>c</li></ul>'],
            'markdown' => ['markdown', "*a* [b](u)\n\n- c\n"],
        ];
    }

    #[DataProvider('imports')]
    public function testTheResultHoldsNoDocumentArray(string $from, string $input): void
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => $from]));

        $this->assertFalse(property_exists($result, 'decodedTree'));
        $this->assertFalse(property_exists($result, 'document'));
        $this->assertFalse(method_exists($result, 'treeArray'));
        $this->assertSame('document', ImportTree::array($result)['type']);
    }

    public function testImportAndLayoutResultsExposeTreeWithoutDocumentAlias(): void
    {
        $imported = Carve::importDocument('<p>hi</p>');
        $layout = Carve::parseWithLayout("hi\n");

        $this->assertArrayHasKey('tree', get_object_vars($imported));
        $this->assertArrayNotHasKey('document', get_object_vars($imported));
        $this->assertFalse(property_exists($imported, 'document'));
        $this->assertArrayHasKey('tree', get_object_vars($layout));
        $this->assertArrayNotHasKey('document', get_object_vars($layout));
    }

    public function testTheDecodedDocumentIsTheImportedArray(): void
    {
        $result = HtmlImporter::import('<p lang="fr">a <strong>b</strong></p>');

        $this->assertSame(Corpus::sorted([
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                [
                    'type' => 'paragraph',
                    'children' => [
                        ['type' => 'text', 'value' => 'a '],
                        ['type' => 'strong', 'children' => [['type' => 'text', 'value' => 'b']]],
                    ],
                    'lang' => 'fr',
                ],
            ],
        ]), Corpus::sorted(ImportTree::array($result)));
    }

    public function testTheConstructorTakesTheTreeJson(): void
    {
        $result = new ImportResult('{"type":"document","astVersion":"3.0","children":[]}', [], '');

        $this->assertSame([], $result->tree->children);
    }

    public function testASerializedResultKeepsItsDocument(): void
    {
        $html = '<p><em>a</em></p>';
        $expected = ImportTree::array(HtmlImporter::import($html));

        $copy = unserialize(serialize(HtmlImporter::import($html)));
        $clone = clone HtmlImporter::import($html);

        $this->assertInstanceOf(ImportResult::class, $copy);
        $this->assertSame($expected, ImportTree::array($copy));
        $this->assertSame('document', $copy->tree->type()->value);
        $this->assertSame($expected, ImportTree::array($clone));
    }

    public function testAPayloadWithTheUndecodedDocumentIsRead(): void
    {
        $result = HtmlImporter::import('<p><em>a</em></p>');
        $expected = ImportTree::array($result);
        $json = (string)json_encode($expected);
        // The payload a lazy result gave before it had `__serialize()`: the private JSON field, no document.
        $payload = 'O:' . strlen(ImportResult::class) . ':"' . ImportResult::class . '":3:{'
            . 's:6:"source";' . serialize($result->source)
            . 's:' . (strlen(ImportResult::class) + 14) . ':"' . "\0" . ImportResult::class . "\0" . 'documentJson";' . serialize($json)
            . 's:4:"tree";' . serialize($result->tree) . '}';

        $copy = unserialize($payload);

        $this->assertInstanceOf(ImportResult::class, $copy);
        $this->assertSame($expected, ImportTree::array($copy));
    }

    /**
     * carve-php#5965: without the tree check the tree is read from the JSON on its first read.
     */
    public function testLegacySerializedResultKeepsItsArray(): void
    {
        $result = HtmlImporter::import('<p><em>a</em></p>');
        $expected = ImportTree::array($result);
        $payload = 'O:' . strlen(ImportResult::class) . ':"' . ImportResult::class . '":2:{'
            . 's:4:"tree";' . serialize($result->tree)
            . 's:8:"document";' . serialize($expected) . '}';

        $copy = unserialize($payload);

        $this->assertInstanceOf(ImportResult::class, $copy);
        $this->assertSame($expected, ImportTree::array($copy));
        $this->assertFalse(property_exists($copy, 'document'));
    }

    public function testTheTreeIsReadOnFirstReadWithoutTheCheck(): void
    {
        $html = '<p><em>a</em> <a href="u">[b] c</a></p>';
        $checked = HtmlImporter::import($html);
        $result = HtmlImporter::import($html, checksTree: false);
        $property = new ReflectionProperty(ImportResult::class, 'tree');

        $this->assertSame($checked->source, $result->source);
        $this->assertSame($checked->codes(), $result->codes());
        $this->assertFalse($property->isInitialized($result));
        $this->assertTrue(isset($result->tree));
        $tree = $result->tree;
        $this->assertTrue($property->isInitialized($result));
        $this->assertSame($tree, $result->tree);
        $this->assertSame(Carve::encodeTree($checked->tree), Carve::encodeTree($tree));
        $this->assertSame(ImportTree::array($checked), ImportTree::array($result));
    }

    public function testAResultWithoutTheCheckSerializesItsTree(): void
    {
        $html = '<p><em>a</em></p>';
        $copy = unserialize(serialize(HtmlImporter::import($html, checksTree: false)));

        $this->assertInstanceOf(ImportResult::class, $copy);
        $this->assertSame(Carve::encodeTree(HtmlImporter::import($html)->tree), Carve::encodeTree($copy->tree));
    }

    public function testASerializedResultKeepsItsDiagnosticKeys(): void
    {
        $result = HtmlImporter::import('<p><em>a</em></p>');
        $keyed = new ImportResult($result->tree, [

            'first' => new Diagnostic(
                new RecordCode('c'),
                Severity::Warning,
                Channel::RenderLoss,
                'm',
                '',
            ),
        ], '');

        $copy = unserialize(serialize($keyed));

        $this->assertInstanceOf(ImportResult::class, $copy);
        $this->assertSame(['first' => 'c'], $copy->codes());
    }

    public function testAnOverDeepInlineTreeIsRefusedBeforeTheWriter(): void
    {
        $this->expectException(ImportInputError::class);
        $this->expectExceptionMessage('The input exceeds the nesting limits of a tree (C2-A-171)');

        HtmlImporter::import(str_repeat('<em>', Tables::INLINE_DEPTH + 1) . 'a');
    }

    public function testTheDeepestInlineTreeStillImports(): void
    {
        $result = HtmlImporter::import(str_repeat('<em>', Tables::INLINE_DEPTH - 1) . 'a');

        $this->assertSame('paragraph', $result->tree->children[0]->type()->value ?? null);
    }

    public function testTheArrayDepthCheckCountsAsTheReader(): void
    {
        $inline = ['type' => 'text', 'value' => 'a'];
        for ($i = 0; $i < Tables::INLINE_DEPTH; $i++) {
            $inline = ['type' => 'emphasis', 'children' => [$inline]];
        }
        $deepest = ['type' => 'document', 'astVersion' => '3.0', 'children' => [['type' => 'paragraph', 'children' => [$inline]]]];
        $over = $deepest;
        $over['children'][0]['children'][0] = ['type' => 'strong', 'children' => [$inline]];

        $this->assertFalse(TreeReader::exceedsDepth($deepest));
        $this->assertTrue(TreeReader::exceedsDepth($over));
    }

    /**
     * The ticket's reproduction: 576 KB of emphasis paragraphs, 96,001 nodes.
     */
    public function testThirtyTwoThousandEmphasisParagraphsImportUnder128Megabytes(): void
    {
        $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
        $program = 'require ' . var_export($autoload, true) . '; '
            . '$result = \\MarkupCarve\\Carve\\Carve::importDocument(str_repeat("<p><em>a</em></p>\n", 32000)); '
            . '$first = $result->tree->children[0]; '
            . 'echo count(
                $result->tree->children,
            ), ":", $first->type()->value, ":", $first->children[0]->type()->value, ":", strlen($result->source);';

        $process = proc_open([PHP_BINARY, '-d', 'memory_limit=128M', '-r', $program], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);
        self::assertIsResource($process);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        self::assertSame(0, proc_close($process), $stderr);
        self::assertSame('32000:paragraph:emphasis:159999', $stdout);
    }
}

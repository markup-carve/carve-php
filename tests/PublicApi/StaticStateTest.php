<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Property;
use PhpParser\Node\Stmt\Static_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * D1 (typed-api plan v2): the JSON, import and CLI modules keep static state only on these lists. Lint has its own
 * list in LintStaticStateTest.
 */
final class StaticStateTest extends TestCase
{
    /**
     * Input-independent compiled data: bundled schemas, per-class plans, converters, the CLI flag table.
     *
     * @var array<string>
     */
    private const COMPILED = [
        'AnnotationRangeCheck::$rangeSchema',
        'AnnotationRangeCheck::$schema',
        'AnnotationRangeCheck::$slots',
        'CliCatalog::$instance',
        'GfmAbbreviationExpansion::$authored',
        'GfmAbbreviationExpansion::$converter',
        'HtmlParser::$tagsInRawText',
        'SchemaValidator::$compiled',
        'SchemaValidator::$regexes',
        'TreeReader::$schema',
        'TypedTree::$classes',
        'TypedTree::$enums',
        'TypedTree::$fields',
        'TypedTree::$listItems',
        'TypedTree::$plans',
        'ViewCheck::$compiled',
        'ViewCheck::$refs',
        'ViewCheck::$root',
    ];

    /**
     * Input-dependent state still to move onto an instance or the object it describes. This list only shrinks.
     *
     * @var array<string>
     */
    private const PENDING = [
        // Bounded memos keyed by object keys of the input, read by the writer's fingerprints.
        'TreeEncoder::$keyJson',
        'TreeEquality::$layouts',
        // Weak side tables of a result or node; D4 moves the parse origin onto the document.
        'HtmlImporter::$losses',
        'Notes::$generated',
        'TypedSources::$engineTrees',
        'TypedSources::$resolvedHeadingIds',
        'TypedSources::$sources',
    ];

    public function testJsonImportAndCliHoldStaticStateOnlyOnTheLists(): void
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $finder = new NodeFinder();
        $found = [];
        foreach (['Json', 'Import', 'Cli'] as $module) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src/' . $module));
            foreach ($files as $file) {
                if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                    continue;
                }
                $ast = $parser->parse((string)file_get_contents($file->getPathname())) ?? [];
                foreach ($finder->findInstanceOf($ast, ClassLike::class) as $class) {
                    foreach ($finder->findInstanceOf($class->stmts, Property::class) as $property) {
                        if (!$property->isStatic()) {
                            continue;
                        }
                        foreach ($property->props as $prop) {
                            $found[] = $class->name . '::$' . $prop->name;
                        }
                    }
                }
                foreach ($finder->findInstanceOf($ast, Static_::class) as $static) {
                    $found[] = $file->getFilename() . ':' . $static->getStartLine() . ' function static';
                }
            }
        }
        sort($found);
        $allowed = [...self::COMPILED, ...self::PENDING];
        sort($allowed);

        self::assertSame($allowed, $found);
    }
}

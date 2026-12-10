<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Export\AnsiExporter;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResolver;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Output\WriterRegistry;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * `Carve::writeTo()` on the typed writers (carve-php#6658, stage C1d misc), and the typed plain export of a document
 * with snippet definitions and cross-references.
 */
final class TreeWriteToTypedTest extends TestCase
{
    public function testAnsiWithoutColorsKeepsTheLayout(): void
    {
        $tree = Carve::parse("# Hi\n\nSee *x* </#Hi>.\n");

        self::assertSame("Hi\n══\n\nSee x Hi.\n", Carve::writeTo('ansi', $tree, null, new WriterRegistry([new AnsiExporter(false)])));
        self::assertStringContainsString("\e[", Carve::writeTo('ansi', $tree));
    }

    public function testAnIncludeResolverObjectIsAccepted(): void
    {
        $resolver = new class implements IncludeResolver {
            public function resolve(IncludeRequest $request): IncludeResponse
            {
                return new IncludeResponse("inc\n", 'a.crv');
            }
        };

        self::assertSame('<p>x</p>', Carve::writeTo('html', Carve::parse("x\n"), Opts::of(['includes' => ['resolver' => $resolver]])));
    }

    public function testPlainExportResolvesAHeadingCopyUnderTheParsedValue(): void
    {
        $source = "{\$v}: Big Name\n\n# go {{ \$v }}\n\nSee </#go-Big-Name> and </#go-big-name>.\n";
        $tree = Carve::parse($source, new Options(headingIds: HeadingIds::Lower));

        self::assertSame("go Big Name\n\nSee </#go-Big-Name> and go Big Name.\n", Carve::writeTo('plain', $tree));
    }
}

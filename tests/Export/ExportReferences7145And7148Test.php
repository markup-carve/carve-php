<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * Ports carve-js test/export-unresolved-attributes-7145.test.ts and test/export-heading-ids-7148.test.ts
 * (markup-carve/carve#7145, carve#7148, carve#7175, carve-js#5929, carve-js#5968).
 */
final class ExportReferences7145And7148Test extends TestCase
{
    public function testUnresolvedReferenceKeepsItsAttributeRun(): void
    {
        $source = "See [a][]{.c} and ![b][]{.c}.\n";
        self::assertSame('<p>See [a][]{.c} and ![b][]{.c}.</p>', Carve::render($source));
        foreach (['plain', 'ansi'] as $target) {
            self::assertSame($source, Carve::writeTo($target, Carve::parse($source)));
        }
        self::assertSame("See [a\\][\\]{.c} and ![b\\][\\]{.c}.\n", Carve::writeTo('markdown', Carve::parse($source)));
    }

    public function testEveryReferenceFormInTheFixedOrder(): void
    {
        $tree = Carve::parse("[t][k]{.a #i k=\"x y\"} [s][]{#j} ![alt][k]{k=v}\n");
        self::assertSame("[t][k]{#i .a k=\"x y\"} [s][]{#j} ![alt][k]{k=v}\n", Carve::writeTo('plain', $tree));
        self::assertSame("[t\\][k\\]{#i .a k=\"x y\"} [s\\][\\]{#j} ![alt\\][k\\]{k=v}\n", Carve::writeTo('markdown', $tree));
    }

    public function testReferenceStaysUnresolvedWhereTheHtmlOfTheSameOptionLeavesIt(): void
    {
        $source = "# Getting Started\n\nSee </#Getting-Started>.\n";
        self::assertStringContainsString(
            '<p>See &lt;/#Getting-Started&gt;.</p>',
            Carve::render($source, Opts::of(['headingIds' => 'lower'])),
        );
        $tree = Carve::parse($source, Opts::of(['headingIds' => 'lower']));
        self::assertSame("# Getting Started\n\nSee </#Getting-Started>.\n", Carve::writeTo('markdown', $tree));
        foreach (['plain', 'ansi'] as $target) {
            self::assertStringContainsString("\nSee </#Getting-Started>.\n", Carve::writeTo($target, $tree));
        }
    }

    public function testResolvesTheReferenceTheParseIdsName(): void
    {
        $tree = Carve::parse("# Getting Started\n\nSee </#getting-started>.\n", Opts::of(['headingIds' => 'lower']));
        self::assertSame("# Getting Started\n\nSee [Getting Started](#getting-started).\n", Carve::writeTo('markdown', $tree));
        self::assertSame("Getting Started\n\nSee Getting Started.\n", Carve::writeTo('plain', $tree));
    }

    public function testResolvesNoGeneratedIdUnderOff(): void
    {
        $tree = Carve::parse("# Getting Started\n\nSee </#Getting-Started>.\n", Opts::of(['headingIds' => 'off']));
        self::assertSame("Getting Started\n\nSee </#Getting-Started>.\n", Carve::writeTo('plain', $tree));
    }

    public function testHeadingWithASnippetUseResolvesAsTheHtmlDoes(): void
    {
        $source = "{\$v}: Big Name\n\n# Go {{ \$v }}\n\nSee </#Go-Big-Name> and </#go-big-name>.\n";
        self::assertStringContainsString(
            '<p>See <a href="#Go-Big-Name">Go Big Name</a> and &lt;/#go-big-name&gt;.</p>',
            Carve::render($source),
        );
        self::assertStringContainsString("\nSee Go Big Name and </#go-big-name>.\n", Carve::writeTo('plain', Carve::parse($source)));
        $lower = Carve::parse($source, Opts::of(['headingIds' => 'lower']));
        self::assertStringContainsString("\nSee </#Go-Big-Name> and Go Big Name.\n", Carve::writeTo('plain', $lower));
    }

    public function testRegeneratesSnippetHeadingIdsUnderTheValueOfTheParseWhenTheIdsFitSeveralValues(): void
    {
        $source = "{\$v}: Big Name\n\n# go {{ \$v }}\n\nSee </#go-Big-Name> and </#go-big-name>.\n";
        self::assertStringContainsString(
            '<p>See &lt;/#go-Big-Name&gt; and <a href="#go-big-name">go Big Name</a>.</p>',
            Carve::render($source, Opts::of(['headingIds' => 'lower'])),
        );
        $tree = Carve::parse($source, Opts::of(['headingIds' => 'lower']));
        self::assertStringContainsString("\nSee </#go-Big-Name> and go Big Name.\n", Carve::writeTo('plain', $tree));
        self::assertStringContainsString("\nSee </#go-Big-Name> and [go Big Name](#go-big-name).\n", Carve::writeTo('markdown', $tree));
        self::assertStringContainsString("\nSee go Big Name and </#go-big-name>.\n", Carve::writeTo('plain', Carve::parse($source)));
    }

    public function testInfersTheValueAgainWhenAnEditLeftIdsTheResolvedValueDoesNotGive(): void
    {
        $tree = Carve::parse(
            "{\$v}: Big Name\n\n# go {{ \$v }}\n\nSee </#Go-Big-Name> and </#go-big-name>.\n",
            Opts::of(['headingIds' => 'lower']),
        );
        foreach ($tree->children as $index => $child) {
            if (!$child instanceof Heading) {
                continue;
            }
            $text = $child->children[0] ?? null;
            if ($text instanceof Text) {
                $child = $child->withChild(0, $text->withValue('Go '));
            }
            $tree = $tree->withChild($index, $child->withGeneratedId('Go'));

            break;
        }
        self::assertStringContainsString("\nSee Go Big Name and </#go-big-name>.\n", Carve::writeTo('plain', $tree));
    }

    public function testATreeThatWasNotResolvedKeepsKeepCase(): void
    {
        $tree = Carve::parse("# Getting Started\n\nSee </#Getting-Started>.\n", Opts::of(['headingIds' => 'lower']));
        $tree = $tree->withStages(null);
        foreach ($tree->children as $index => $child) {
            if ($child instanceof Heading) {
                $tree = $tree->withChild($index, $child->withGeneratedId(null));
            }
        }
        self::assertSame("Getting Started\n\nSee Getting Started.\n", Carve::writeTo('plain', $tree));
    }
}

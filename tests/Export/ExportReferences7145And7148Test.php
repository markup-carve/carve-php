<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Engine;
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
        self::assertSame('<p>See [a][]{.c} and ![b][]{.c}.</p>', Engine::render($source));
        foreach (['plain', 'ansi'] as $target) {
            self::assertSame($source, Engine::writeTo($target, Engine::parse($source)));
        }
        self::assertSame("See [a\\][\\]{.c} and ![b\\][\\]{.c}.\n", Engine::writeTo('markdown', Engine::parse($source)));
    }

    public function testEveryReferenceFormInTheFixedOrder(): void
    {
        $tree = Engine::parse("[t][k]{.a #i k=\"x y\"} [s][]{#j} ![alt][k]{k=v}\n");
        self::assertSame("[t][k]{#i .a k=\"x y\"} [s][]{#j} ![alt][k]{k=v}\n", Engine::writeTo('plain', $tree));
        self::assertSame("[t\\][k\\]{#i .a k=\"x y\"} [s\\][\\]{#j} ![alt\\][k\\]{k=v}\n", Engine::writeTo('markdown', $tree));
    }

    public function testReferenceStaysUnresolvedWhereTheHtmlOfTheSameOptionLeavesIt(): void
    {
        $source = "# Getting Started\n\nSee </#Getting-Started>.\n";
        self::assertStringContainsString('<p>See &lt;/#Getting-Started&gt;.</p>', Engine::render($source, ['headingIds' => 'lower']));
        $tree = Engine::parse($source, ['headingIds' => 'lower']);
        self::assertSame("# Getting Started\n\nSee </#Getting-Started>.\n", Engine::writeTo('markdown', $tree));
        foreach (['plain', 'ansi'] as $target) {
            self::assertStringContainsString("\nSee </#Getting-Started>.\n", Engine::writeTo($target, $tree));
        }
    }

    public function testResolvesTheReferenceTheParseIdsName(): void
    {
        $tree = Engine::parse("# Getting Started\n\nSee </#getting-started>.\n", ['headingIds' => 'lower']);
        self::assertSame("# Getting Started\n\nSee [Getting Started](#getting-started).\n", Engine::writeTo('markdown', $tree));
        self::assertSame("Getting Started\n\nSee Getting Started.\n", Engine::writeTo('plain', $tree));
    }

    public function testResolvesNoGeneratedIdUnderOff(): void
    {
        $tree = Engine::parse("# Getting Started\n\nSee </#Getting-Started>.\n", ['headingIds' => 'off']);
        self::assertSame("Getting Started\n\nSee </#Getting-Started>.\n", Engine::writeTo('plain', $tree));
    }

    public function testHeadingWithASnippetUseResolvesAsTheHtmlDoes(): void
    {
        $source = "{\$v}: Big Name\n\n# Go {{ \$v }}\n\nSee </#Go-Big-Name> and </#go-big-name>.\n";
        self::assertStringContainsString(
            '<p>See <a href="#Go-Big-Name">Go Big Name</a> and &lt;/#go-big-name&gt;.</p>',
            Engine::render($source),
        );
        self::assertStringContainsString("\nSee Go Big Name and </#go-big-name>.\n", Engine::writeTo('plain', Engine::parse($source)));
        $lower = Engine::parse($source, ['headingIds' => 'lower']);
        self::assertStringContainsString("\nSee </#Go-Big-Name> and Go Big Name.\n", Engine::writeTo('plain', $lower));
    }

    public function testRegeneratesSnippetHeadingIdsUnderTheValueOfTheParseWhenTheIdsFitSeveralValues(): void
    {
        $source = "{\$v}: Big Name\n\n# go {{ \$v }}\n\nSee </#go-Big-Name> and </#go-big-name>.\n";
        self::assertStringContainsString(
            '<p>See &lt;/#go-Big-Name&gt; and <a href="#go-big-name">go Big Name</a>.</p>',
            Engine::render($source, ['headingIds' => 'lower']),
        );
        $tree = Engine::parse($source, ['headingIds' => 'lower']);
        self::assertStringContainsString("\nSee </#go-Big-Name> and go Big Name.\n", Engine::writeTo('plain', $tree));
        self::assertStringContainsString("\nSee </#go-Big-Name> and [go Big Name](#go-big-name).\n", Engine::writeTo('markdown', $tree));
        self::assertStringContainsString("\nSee go Big Name and </#go-big-name>.\n", Engine::writeTo('plain', Engine::parse($source)));
    }

    public function testInfersTheValueAgainWhenAnEditLeftIdsTheResolvedValueDoesNotGive(): void
    {
        $tree = Engine::parse("{\$v}: Big Name\n\n# go {{ \$v }}\n\nSee </#Go-Big-Name> and </#go-big-name>.\n", ['headingIds' => 'lower']);
        foreach ($tree->children ?? [] as $child) {
            if ($child->type !== 'heading') {
                continue;
            }
            $text = $child->children[0] ?? null;
            if ($text !== null && $text->type === 'text') {
                $text->f['value'] = 'Go ';
            }
            $child->f['generatedId'] = 'Go';

            break;
        }
        self::assertStringContainsString("\nSee Go Big Name and </#go-big-name>.\n", Engine::writeTo('plain', $tree));
    }

    public function testATreeThatWasNotResolvedKeepsKeepCase(): void
    {
        $tree = Engine::parse("# Getting Started\n\nSee </#Getting-Started>.\n", ['headingIds' => 'lower']);
        unset($tree->f['stages']);
        foreach ($tree->children ?? [] as $child) {
            unset($child->f['generatedId']);
        }
        self::assertSame("Getting Started\n\nSee Getting Started.\n", Engine::writeTo('plain', $tree));
    }
}

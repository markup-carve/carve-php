<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\SnippetDefinition;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Extension\DocumentTransform;
use MarkupCarve\Carve\Generated\Options;
use PHPUnit\Framework\TestCase;

/**
 * The write-loss audit compares a node without its lost children with what reads back; a snippet definition whose
 * only child is lost has no such form, and the audit reports the loss instead of building an empty definition.
 */
final class LostOnlyChildTest extends TestCase
{
    public function testWriteReportsTheLostOnlyChildOfADefinition(): void
    {
        $result = Carve::writeWithDiagnostics(self::withLang(Carve::parse("{\$x}: Hello\n\n{{ \$x }}\n")));

        self::assertSame("{\$x}: Hello\n\n{{ \$x }}\n", $result->source);
        self::assertCount(1, $result->diagnostics);
        self::assertStringStartsWith('/children/0', (string)$result->diagnostics[0]->path);
    }

    public function testRoundtripRenderWritesTheTemplateOfAnEditedDefinition(): void
    {
        $edit = new DocumentTransform('lang', self::withLang(...));
        $result = Carve::renderWithDocumentTransforms("{\$x}: Hello\n\n{{ \$x }}\n", [$edit], new Options(roundtrip: true));

        self::assertSame(
            "<template data-carve-snippets>{\$x}: Hello</template>\n<p data-carve-snippet=\"1:block:\$x\">Hello</p>",
            $result->html,
        );
        self::assertSame([['structure-unspellable', '/children/0']], self::shape($result->diagnostics));
    }

    private static function withLang(Document $doc): Document
    {
        $children = [];
        foreach ($doc->children as $child) {
            $text = $child instanceof SnippetDefinition ? $child->children[0] : null;
            $children[] = $child instanceof SnippetDefinition && $text instanceof Text
                ? $child->withChildren([$text->withLang('de')])
                : $child;
        }

        return $doc->withChildren($children);
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return array<array{string, string|null}>
     */
    private static function shape(array $diagnostics): array
    {
        return array_map(static fn (Diagnostic $d): array => [$d->code, $d->path], $diagnostics);
    }
}

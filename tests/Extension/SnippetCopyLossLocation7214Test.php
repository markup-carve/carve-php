<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\DocumentTransform;
use MarkupCarve\Carve\Html\Typed\ReadonlyTransforms;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\TestCase;

final class SnippetCopyLossLocation7214Test extends TestCase
{
    public function testLossInEditedCopyNamesTheAuthoredReference(): void
    {
        $source = "{\$x}: a [^n]\n\n{{ \$x }}\n\n[^n]: Note\n";
        $options = new Options(roundtrip: true, profile: RenderProfile::Comment);
        $edit = new DocumentTransform('copy', static function (Document $view): Document {
            $blocks = $view->children;
            $copy = $blocks[1] ?? null;
            self::assertInstanceOf(Paragraph::class, $copy);
            $blocks[1] = $copy->withChildren($copy->children);

            return $view->withChildren($blocks);
        });

        $readonly = (new ReadonlyTransforms())->of($source, [$edit], $options, null);
        $engine = Engine::renderWithDocumentTransforms($source, [$edit], $options);

        self::assertNotNull($readonly);
        self::assertSame($engine->html, $readonly->html);
        self::assertSame(self::losses($engine->diagnostics), self::losses($readonly->diagnostics));
        self::assertSame(['/children/0/children/1', 8, 12], self::losses($readonly->diagnostics)[0]);
    }

    public function testEditedReferenceItselfKeepsTheEngineLocation(): void
    {
        $source = "{\$x}: a [^n]\n\n{{ \$x }}\n\n[^n]: Note\n";
        $options = new Options(roundtrip: true, profile: RenderProfile::Comment);
        $edit = new DocumentTransform('reference', static function (Document $view): Document {
            $blocks = $view->children;
            $copy = $blocks[1] ?? null;
            self::assertInstanceOf(Paragraph::class, $copy);
            $children = $copy->children;
            $reference = $children[1] ?? null;
            self::assertInstanceOf(FootnoteRef::class, $reference);
            $children[1] = $reference->withKey('other');
            $blocks[1] = $copy->withChildren($children);

            return $view->withChildren($blocks);
        });

        $readonly = (new ReadonlyTransforms())->of($source, [$edit], $options, null);
        $engine = Engine::renderWithDocumentTransforms($source, [$edit], $options);

        self::assertNotNull($readonly);
        self::assertSame($engine->html, $readonly->html);
        self::assertSame(self::losses($engine->diagnostics), self::losses($readonly->diagnostics));
    }

    public function testInsertedReferenceInEditedCopyHasNoAuthoredLocation(): void
    {
        $source = "{\$x}: a [^n]\n\n{{ \$x }}\n\n[^n]: Note\n";
        $options = new Options(roundtrip: true, profile: RenderProfile::Comment);
        $edit = new DocumentTransform('append-reference', static function (Document $view): Document {
            $blocks = $view->children;
            $copy = $blocks[1] ?? null;
            self::assertInstanceOf(Paragraph::class, $copy);
            $children = $copy->children;
            $reference = $children[1] ?? null;
            self::assertInstanceOf(FootnoteRef::class, $reference);
            $children[] = $reference->withKey('other');
            $blocks[1] = $copy->withChildren($children);

            return $view->withChildren($blocks);
        });

        $readonly = (new ReadonlyTransforms())->of($source, [$edit], $options, null);
        $engine = Engine::renderWithDocumentTransforms($source, [$edit], $options);

        self::assertNotNull($readonly);
        self::assertSame($engine->html, $readonly->html);
        self::assertSame(self::losses($engine->diagnostics), self::losses($readonly->diagnostics));
        self::assertNull(self::losses($readonly->diagnostics)[1][0]);
    }

    public function testReorderedCopyDoesNotHideOrdinaryReferenceLocation(): void
    {
        $source = "Ordinary [^n]\n\n{\$x}: a [^n]\n\n{{ \$x }}\n\n[^n]: Note\n";
        $options = new Options(roundtrip: true, profile: RenderProfile::Comment);
        $edit = new DocumentTransform('reorder', static function (Document $view): Document {
            $blocks = $view->children;
            $ordinary = $blocks[0] ?? null;
            $copy = $blocks[2] ?? null;
            self::assertInstanceOf(Paragraph::class, $ordinary);
            self::assertInstanceOf(Paragraph::class, $copy);
            $ref = $ordinary->children[1] ?? null;
            self::assertInstanceOf(FootnoteRef::class, $ref);
            $blocks[0] = $copy;
            $blocks[2] = $ordinary->withChildren([...$ordinary->children, $ref->withKey('other')]);

            return $view->withChildren($blocks);
        });

        $readonly = (new ReadonlyTransforms())->of($source, [$edit], $options, null);
        $engine = Engine::renderWithDocumentTransforms($source, [$edit], $options);

        self::assertNotNull($readonly);
        self::assertSame($engine->html, $readonly->html);
        self::assertSame(self::losses($engine->diagnostics), self::losses($readonly->diagnostics));
    }

    public function testAddedSiblingDoesNotLoseInsertedCopyIdentity(): void
    {
        $source = "{\$x}: a [^n]\n\n{{ \$x }}\n\n[^n]: Note\n";
        $options = new Options(roundtrip: true, profile: RenderProfile::Comment);
        $edit = new DocumentTransform('append-sibling', static function (Document $view): Document {
            $blocks = $view->children;
            $copy = $blocks[1] ?? null;
            self::assertInstanceOf(Paragraph::class, $copy);
            $ref = $copy->children[1] ?? null;
            self::assertInstanceOf(FootnoteRef::class, $ref);
            $blocks[1] = $copy->withChildren([...$copy->children, $ref->withKey('other')]);
            $blocks[] = new Paragraph([new Text('Later')]);

            return $view->withChildren($blocks);
        });

        $this->assertMatchesEngine($source, $options, $edit);
    }

    public function testReplacementParagraphDoesNotInheritCopyIdentity(): void
    {
        $source = "{\$x}: a [^n]\n\n{{ \$x }}\n\n[^n]: Note\n";
        $options = new Options(roundtrip: true, profile: RenderProfile::Comment);
        $edit = new DocumentTransform('replace-copy', static function (Document $view): Document {
            $blocks = $view->children;
            $blocks[1] = new Paragraph([new Text('Replacement '), new FootnoteRef('other', 'footnote')]);

            return $view->withChildren($blocks);
        });

        $this->assertMatchesEngine($source, $options, $edit);
    }

    private function assertMatchesEngine(string $source, Options $options, DocumentTransform $edit): void
    {
        $readonly = (new ReadonlyTransforms())->of($source, [$edit], $options, null);
        $engine = Engine::renderWithDocumentTransforms($source, [$edit], $options);

        self::assertNotNull($readonly);
        self::assertSame($engine->html, $readonly->html);
        self::assertSame(self::losses($engine->diagnostics), self::losses($readonly->diagnostics));
    }

    /**
     * @param list<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return list<array{string|null, int|null, int|null}>
     */
    private static function losses(array $diagnostics): array
    {
        return array_map(static fn (Diagnostic $diagnostic): array => [
            $diagnostic->path,
            $diagnostic->range?->startOffset,
            $diagnostic->range?->endOffset,
        ], $diagnostics);
    }
}

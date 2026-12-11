<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\DocumentTransform;
use MarkupCarve\Carve\Html\Typed\ReadonlyTransforms;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\TestCase;

final class ManyCopyLossLocationsTest extends TestCase
{
    public function testRewrittenSiblingCopiesKeepTheirAuthoredLossLocations(): void
    {
        $source = "{\$x}: a [^n]\n\n" . str_repeat("{{ \$x }}\n\n", 128) . "[^n]: Note\n";
        $options = new Options(roundtrip: true, profile: RenderProfile::Comment);
        $edit = new DocumentTransform('rewrite-copies', static function (Document $view): Document {
            $blocks = $view->children;
            foreach ($blocks as $at => $block) {
                if ($block instanceof Paragraph) {
                    $blocks[$at] = $block->withChildren($block->children);
                }
            }

            return $view->withChildren($blocks);
        });

        $readonly = (new ReadonlyTransforms())->of($source, [$edit], $options, null);
        $engine = Engine::renderWithDocumentTransforms($source, [$edit], $options);

        self::assertNotNull($readonly);
        self::assertSame($engine->html, $readonly->html);
        self::assertNotEmpty($readonly->diagnostics);
        self::assertSame(
            array_map(static fn (Diagnostic $item): string => (string)$item->path, $engine->diagnostics),
            array_map(static fn (Diagnostic $item): string => (string)$item->path, $readonly->diagnostics),
        );
    }
}

<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class SnippetTextFieldLoss6512Test extends TestCase
{
    public function testTextAttributesInDefinitionAreReportedAtTheField(): void
    {
        foreach ([false, true] as $nested) {
            $text = ['type' => 'text', 'value' => 'Hello', 'attrs' => ['classes' => ['cue']]];
            $inline = $nested ? ['type' => 'strong', 'children' => [$text]] : $text;
            $tree = Carve::decodeTree(json_encode([
                'astVersion' => '3.0',
                'type' => 'document',
                'children' => [
                    ['type' => 'snippet_definition', 'name' => 'x', 'children' => [$inline]],
                    ['type' => 'snippet_use', 'name' => 'x', 'mode' => 'block'],
                ],
            ], JSON_THROW_ON_ERROR));

            $written = Carve::writeWithDiagnostics($tree);

            self::assertCount(1, $written->diagnostics);
            self::assertSame('field-unspellable', $written->diagnostics[0]->code);
            $path = $nested ? '/children/0/children/0/children/0/attrs' : '/children/0/children/0/attrs';
            self::assertSame($path, $written->diagnostics[0]->path);
        }
    }
}

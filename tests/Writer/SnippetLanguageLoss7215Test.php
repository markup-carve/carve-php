<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Enum\SnippetMode;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node\SnippetUse;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class SnippetLanguageLoss7215Test extends TestCase
{
    public function testLanguageOnTextInDefinitionIsAFieldLoss(): void
    {
        $tree = Carve::decodeTree(<<<'JSON'
            {"astVersion":"3.0","type":"document","children":[
              {"type":"snippet_definition","name":"x","children":[{"type":"text","value":"Hello","lang":"de"}]},
              {"type":"snippet_use","name":"x","mode":"block"}
            ]}
            JSON);

        $result = Carve::writeWithDiagnostics($tree);

        self::assertSame("{\$x}: Hello{:de}\n\n{{ \$x }}\n", $result->source);
        self::assertCount(1, $result->diagnostics);
        self::assertSame('field-unspellable', $result->diagnostics[0]->code->value);
        self::assertSame('/children/0/children/0/value', $result->diagnostics[0]->path);
    }

    public function testLanguageOnAnotherDefinitionKeepsItsOwnPath(): void
    {
        $tree = new Document([
            new SnippetDefinition('a', [new Text('First')]),
            new SnippetDefinition('b', [new Text('Second', lang: 'de')]),
            new SnippetUse('b', SnippetMode::Block),
        ]);

        $result = Carve::writeWithDiagnostics($tree);

        self::assertCount(1, $result->diagnostics);
        self::assertSame('field-unspellable', $result->diagnostics[0]->code->value);
        self::assertSame('/children/1/children/0/value', $result->diagnostics[0]->path);
    }
}
